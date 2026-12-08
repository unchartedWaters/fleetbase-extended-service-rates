<?php

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\Charges;
use Fleetbase\ExtendedServiceRates\Invoices\InvoiceGateway;
use Fleetbase\ExtendedServiceRates\Models\ManualCharge;
use Fleetbase\ExtendedServiceRates\Rating\ManualChargeInput;
use Fleetbase\ExtendedServiceRates\Store\ChargeStore;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\FakeInvoices;
use Fleetbase\ExtendedServiceRates\Tests\Support\Orders;
use Fleetbase\ExtendedServiceRates\Tests\Support\Profiles;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;
use Fleetbase\ExtendedServiceRates\Tests\Support\Subjects;
use Illuminate\Database\Capsule\Manager as Capsule;

// The console's manual charges: added to a customer's order at the amount the engine works out, removed
// once, and listed with the removed ones, only for the company's own orders.

beforeEach(function () {
    Database::fresh();
    Database::seed();
});

function adminCharges(string $now = Stores::NOW, string $company = 'a', ?InvoiceGateway $invoices = null): Charges
{
    return new Charges(Database::company($company), static fn () => new DateTimeImmutable($now), $invoices);
}

function chargeRefusal(Closure $call): array
{
    try {
        $call();
    } catch (AdminRefused $refused) {
        return ['status' => $refused->status] + $refused->body;
    }

    throw new LogicException('not refused');
}

/**
 * @return array<string, mixed>
 */
function hourlyInput(string $quantity = '1.75'): array
{
    return zoned(['charge_key' => 'hourly', 'quantity' => $quantity]);
}

/**
 * The request with the pickup place's timezone the console sends, unless it names one.
 *
 * @param array<string, mixed> $input
 *
 * @return array<string, mixed>
 */
function zoned(array $input): array
{
    return $input + ['timezone' => 'America/Edmonton'];
}

test('a charge is priced from the profile, stored with its version and billed as stored', function () {
    Stores::customer('a');
    $version = Stores::profileOf('a')->currentVersion();

    $added = adminCharges()->add(Database::order('a'), hourlyInput() + ['note' => 'Waited'], Database::user('a'));

    expect($added)->toMatchArray([
        'order_uuid'           => Database::order('a'),
        'charge_key'           => 'hourly',
        'product'              => 'HOURLY',
        'quantity'             => '1.75',
        'amount'               => 7350,
        'line_name'            => 'Hourly charge (1.75 h)',
        'note'                 => 'Waited',
        'profile_version_uuid' => $version?->uuid,
        'state'                => 'active',
        'added_at'             => '2026-11-02T12:00:00+00:00',
        'removed_at'           => null,
        'removed_by'           => null,
    ])
        ->and($added['added_by']['name'])->toBe('User a');
    $quote = Orders::price(['manual' => [
        ManualChargeInput::added($added['charge_key'], $added['product'], $added['line_name'], $added['amount']),
    ]]);
    expect(Orders::lines($quote)[1])->toBe(['HOURLY', 'Hourly charge (1.75 h)', 1, 7350, 7350]);
});

test('an entered amount is kept, and a line name replaces the engine\'s', function () {
    Stores::customer('a');

    $added = adminCharges()->add(
        Database::order('a'),
        zoned(['charge_key' => 'entered', 'amount' => 1000, 'line_name' => 'Gate fee']),
        null,
    );

    expect($added)->toMatchArray(['amount' => 1000, 'quantity' => null, 'line_name' => 'Gate fee', 'added_by' => null]);
});

test('the customer\'s overrides price the charge, and a new version is the one it is stored with', function () {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile, ['manual_charges.hourly.amount' => 5000]);
    Stores::for('a')->addVersion($profile, Profiles::variant(2));

    $added = adminCharges()->add(Database::order('a'), hourlyInput('2'), null);

    expect($added['amount'])->toBe(10000)
        ->and($added['profile_version_uuid'])->toBe(Stores::profileOf('a')->currentVersion()?->uuid);
});

test('the engine\'s rules refuse a charge at the field they are about', function (
    array $input,
    string $key,
    string $path,
) {
    Stores::customer('a');

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), zoned($input), null));

    expect($body['status'])->toBe(422)
        ->and($body['problems'][0])->toMatchArray(['key' => "extended-service-rates.rating.$key", 'path' => $path])
        ->and(ManualCharge::query()->count())->toBe(0);
})->with([
    'an unknown charge'         => [['charge_key' => 'nope'], 'unknown-manual-charge', 'charge_key'],
    'a quantity off its step'   => [hourlyInput('1.1'), 'manual-charge-quantity-invalid', 'quantity'],
    'no quantity'               => [['charge_key' => 'hourly'], 'manual-charge-quantity-invalid', 'quantity'],
    'a quantity too large'      => [hourlyInput('24.25'), 'manual-charge-quantity-invalid', 'quantity'],
    'an amount on a set charge' => [hourlyInput() + ['amount' => 100], 'manual-charge-amount-not-entered', 'amount'],
    'an amount below its limit' => [['charge_key' => 'entered', 'amount' => 700], 'manual-charge-amount-out-of-range', 'amount'],
    'no entered amount'         => [['charge_key' => 'entered'], 'manual-charge-amount-required', 'amount'],
    'a quantity on an entered'  => [
        ['charge_key' => 'entered', 'amount' => 1000, 'quantity' => '1'],
        'manual-charge-takes-no-quantity',
        'quantity',
    ],
]);

test('a charge that is not offered to the customer is refused', function () {
    Stores::customer('a', null, ['manual_charges.hourly.offered' => false]);

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), hourlyInput(), null));

    expect($body['problems'][0])->toMatchArray([
        'key'  => 'extended-service-rates.rating.manual-charge-not-offered',
        'path' => 'charge_key',
    ]);
});

test('a charge above the largest line amount is refused, as it would stop the order rating', function () {
    Stores::for()->saveCustomer(
        Database::customer('a'),
        Stores::profile(),
        ['manual_charges.hourly.amount' => 100000000],
        acceptLargeChange: true,
    );

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), hourlyInput('2'), null));

    expect($body['problems'][0])->toMatchArray(['key' => 'extended-service-rates.rating.amount-too-large', 'path' => 'amount']);
});

test('a request with the wrong kind of value or too much text is refused', function (
    array $input,
    string $key,
    string $path,
) {
    Stores::customer('a');

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), zoned($input), null));

    expect($body['status'])->toBe(422)
        ->and($body['problems'][0])->toMatchArray(['key' => "extended-service-rates.admin.$key", 'path' => $path]);
})->with([
    'no key'           => [['quantity' => '1'], 'field-required', 'charge_key'],
    'a key as a list'  => [['charge_key' => ['hourly']], 'field-required', 'charge_key'],
    'a list quantity'  => [['charge_key' => 'hourly', 'quantity' => [1]], 'field-invalid', 'quantity'],
    'a true quantity'  => [['charge_key' => 'hourly', 'quantity' => true], 'field-invalid', 'quantity'],
    'a text amount'    => [['charge_key' => 'entered', 'amount' => '1000'], 'field-invalid', 'amount'],
    'a decimal amount' => [['charge_key' => 'entered', 'amount' => 1000.5], 'field-invalid', 'amount'],
    'a list note'      => [hourlyInput() + ['note' => ['x']], 'field-invalid', 'note'],
    'a long line name' => [hourlyInput() + ['line_name' => str_repeat('x', 192)], 'text-too-long', 'line_name'],
    'a long note'      => [hourlyInput() + ['note' => str_repeat('x', 256)], 'text-too-long', 'note'],
]);

test('a line name of 191 characters and a note of 255 are kept', function () {
    Stores::customer('a');

    $added = adminCharges()->add(
        Database::order('a'),
        hourlyInput() + ['line_name' => str_repeat('é', 191), 'note' => str_repeat('é', 255)],
        null,
    );

    expect(mb_strlen($added['line_name']))->toBe(191)->and(mb_strlen($added['note']))->toBe(255);
});

test('an unknown order, another company\'s order and a deleted one are not found', function (string $order) {
    Stores::customer('a');
    Stores::customer('b');
    $notFound = ['status' => 404, 'refused' => 'not-found'];

    expect(chargeRefusal(fn () => adminCharges()->add($order, hourlyInput(), null)))->toBe($notFound)
        ->and(chargeRefusal(fn () => adminCharges()->list($order)))->toBe($notFound)
        ->and(ManualCharge::query()->count())->toBe(0);
})->with([
    'an unknown order'         => ['no-such-order'],
    'another company\'s order' => [fn () => Database::order('b')],
    'a deleted order'          => [function () {
        Capsule::table('orders')->where('uuid', Database::order('a'))->update(['deleted_at' => '2026-01-01 00:00:00']);

        return Database::order('a');
    }],
]);

test('the rating date is the pickup\'s date in the timezone sent', function (string $zone, int $amount) {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile);
    Stores::for('a')->addDatedChange($profile, 'manual_charges.hourly.amount', 9000, '2026-11-04');
    // 03:00 UTC on the 4th is still the evening of the 3rd in Edmonton, but morning on the 4th in Berlin.
    Capsule::table('orders')->where('uuid', Database::order('a'))->update(['scheduled_at' => '2026-11-04 03:00:00']);

    $added = adminCharges()->add(Database::order('a'), zoned(['charge_key' => 'hourly', 'quantity' => '1', 'timezone' => $zone]), null);

    expect($added['amount'])->toBe($amount);
})->with([
    'before the change in Edmonton' => ['America/Edmonton', 4200],
    'after the change in Berlin'    => ['Europe/Berlin', 9000],
]);

test('an order with no scheduled time is priced from when it was created', function () {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile);
    Stores::for('a')->addDatedChange($profile, 'manual_charges.hourly.amount', 9000, '2026-11-04');
    Capsule::table('orders')->where('uuid', Database::order('a'))->update(['created_at' => '2026-11-04 12:00:00']);

    $added = adminCharges()->add(Database::order('a'), hourlyInput('1'), null);

    expect($added['amount'])->toBe(9000);
});

test('without a timezone the profile\'s scheduling timezone is used, and a made-up one is refused', function () {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile);
    Stores::for('a')->addDatedChange($profile, 'manual_charges.hourly.amount', 9000, '2026-11-04');
    Capsule::table('orders')->where('uuid', Database::order('a'))->update(['scheduled_at' => '2026-11-04 03:00:00']);
    $input = ['charge_key' => 'hourly', 'quantity' => '1'];

    // The example profile schedules in UTC, where that pickup is on the 4th; Edmonton is still on the 3rd.
    expect(adminCharges()->add(Database::order('a'), $input, null)['amount'])->toBe(9000)
        ->and(adminCharges()->add(Database::order('a'), $input + ['timezone' => 'America/Edmonton'], null)['amount'])->toBe(4200);

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), $input + ['timezone' => 'EST'], null));
    expect($body['problems'][0])->toMatchArray(['key' => 'extended-service-rates.rating.timezone-invalid', 'path' => 'timezone']);

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), $input + ['timezone' => ['x']], null));
    expect($body['problems'][0])->toMatchArray(['key' => 'extended-service-rates.admin.field-invalid', 'path' => 'timezone'])
        ->and(ManualCharge::query()->count())->toBe(2);
});

test('an order placed by a vendor takes no charge, even when its uuid is a priced customer\'s', function () {
    Stores::customer('a');
    Capsule::table('orders')->where('uuid', Database::order('a'))->update(['customer_type' => 'Fleetbase\\FleetOps\\Models\\Vendor']);

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), hourlyInput(), null));

    expect($body['problems'][0]['key'])->toBe('extended-service-rates.admin.order-not-priced');
});

test('an order whose customer is not set up for rating takes no charge', function () {
    Stores::profile('a');

    $body = chargeRefusal(fn () => adminCharges()->add(Database::order('a'), hourlyInput(), null));

    expect($body['status'])->toBe(422)
        ->and($body['problems'][0]['key'])->toBe('extended-service-rates.admin.order-not-priced');
});

test('an order whose customer has no profile of its own is priced from the default profile', function () {
    Subjects::settings('a', Stores::profile('a')->uuid);

    $charge = adminCharges()->add(Database::order('a'), hourlyInput(), null);

    expect($charge)->toBeArray();
});

test('an order takes at most 20 charges not removed', function () {
    Stores::customer('a');
    $add     = fn () => adminCharges()->add(Database::order('a'), hourlyInput(), null);
    $charges = array_map($add, range(1, ChargeStore::MAX_PER_ORDER));

    $body = chargeRefusal($add);

    expect($body['status'])->toBe(422)
        ->and($body['problems'][0])->toMatchArray([
            'key'    => 'extended-service-rates.store.too-many-charges',
            'params' => ['max' => 20],
        ])
        ->and(ManualCharge::query()->count())->toBe(20);

    adminCharges()->remove($charges[0]['uuid'], null);
    expect($add()['state'])->toBe('active');
});

test('a charge is removed once, keeping who removed it', function () {
    Stores::customer('a');
    $added = adminCharges()->add(Database::order('a'), hourlyInput(), null);

    $removed = adminCharges('2026-11-03T08:00:00Z')->remove($added['uuid'], Database::user('a'));
    $again   = chargeRefusal(fn () => adminCharges()->remove($added['uuid'], null));

    expect($removed)->toMatchArray(['state' => 'removed', 'removed_at' => '2026-11-03T08:00:00+00:00'])
        ->and($removed['removed_by']['name'])->toBe('User a')
        ->and($again['status'])->toBe(422)
        ->and($again['problems'][0]['key'])->toBe('extended-service-rates.store.charge-removed');
});

test('an unknown charge, or another company\'s, can\'t be removed', function () {
    Stores::customer('b');
    $other = adminCharges(company: 'b')->add(Database::order('b'), hourlyInput(), null);

    expect(chargeRefusal(fn () => adminCharges()->remove($other['uuid'], null)))
        ->toBe(['status' => 404, 'refused' => 'not-found'])
        ->and(chargeRefusal(fn () => adminCharges()->remove('no-such-charge', null)))
        ->toBe(['status' => 404, 'refused' => 'not-found'])
        ->and(ManualCharge::query()->whereNotNull('removed_at')->count())->toBe(0);
});

test('the list shows the order\'s charges, removed ones too, newest first', function () {
    Stores::customer('a');
    Stores::customer('b');
    $old     = adminCharges('2026-11-01T09:00:00Z')->add(Database::order('a'), hourlyInput('1'), null);
    $new     = adminCharges('2026-11-02T09:00:00Z')->add(Database::order('a'), zoned(['charge_key' => 'entered', 'amount' => 900]), null);
    $middle  = adminCharges('2026-11-01T18:00:00Z')->add(Database::order('a'), hourlyInput('2'), null);
    adminCharges(company: 'b')->add(Database::order('b'), hourlyInput(), null);
    adminCharges()->remove($middle['uuid'], Database::user('a'));

    $listed = adminCharges()->list(Database::order('a'))['charges'];

    expect(array_column($listed, 'uuid'))->toBe([$new['uuid'], $middle['uuid'], $old['uuid']])
        ->and(array_column($listed, 'state'))->toBe(['active', 'removed', 'active'])
        ->and($listed[1]['removed_by']['name'])->toBe('User a')
        ->and(adminCharges()->list(Database::order('a'))['charges'][2]['amount'])->toBe(4200)
        ->and(adminCharges(company: 'b')->list(Database::order('b'))['charges'])->toHaveCount(1);
});

test('an order with no charges lists none', function () {
    expect(adminCharges()->list(Database::order('a')))->toBe(['charges' => []]);
});

test('a charge is billed on the order\'s open invoice and remembers which, and then it can\'t be removed', function () {
    Stores::customer('a');
    $gateway = new FakeInvoices(['uuid' => 'inv-1', 'status' => 'sent', 'currency' => 'CAD']);

    $added = adminCharges(Stores::NOW, 'a', $gateway)->add(Database::order('a'), hourlyInput(), null);

    expect($added['invoice_uuid'])->toBe('inv-1')
        ->and($gateway->calls)->toBe([['addLine', 'inv-1', 'Hourly charge (1.75 h)', 7350]])
        ->and(ManualCharge::query()->count())->toBe(1);
    $body = chargeRefusal(fn () => adminCharges(Stores::NOW, 'a', $gateway)->remove($added['uuid'], null));
    expect($body['status'])->toBe(422)
        ->and($body['problems'][0]['key'])->toBe('extended-service-rates.admin.charge-billed');
});

test('a charge on an order with no invoice is stored unbilled and can be removed', function () {
    Stores::customer('a');
    $gateway = new FakeInvoices(null);

    $added   = adminCharges(Stores::NOW, 'a', $gateway)->add(Database::order('a'), hourlyInput(), null);
    $removed = adminCharges(Stores::NOW, 'a', $gateway)->remove($added['uuid'], null);

    expect($added['invoice_uuid'])->toBeNull()
        ->and($gateway->calls)->toBe([])
        ->and($removed['state'])->toBe('removed');
});

test('a charge refused when it is added is not billed', function () {
    Stores::customer('a');
    $gateway = new FakeInvoices(['uuid' => 'inv-1', 'status' => 'sent', 'currency' => 'CAD']);

    chargeRefusal(fn () => adminCharges(Stores::NOW, 'a', $gateway)->add(Database::order('a'), zoned(['charge_key' => 'nope']), null));

    expect($gateway->calls)->toBe([]);
});

test('the charges an order can be given are its profile\'s offered ones, with what each asks for', function () {
    Stores::customer('a');

    $offered = adminCharges()->offered(Database::order('a'));

    expect($offered)->toBe([
        ['key' => 'hourly', 'name' => 'Hourly charge', 'quantity' => ['unit' => 'h', 'step' => '0.25', 'maximum' => '24'], 'entered' => null],
        ['key' => 'entered', 'name' => 'Entered charge', 'quantity' => null, 'entered' => ['minimum' => 800, 'maximum' => 15000]],
    ]);
});

test('a charge that is not offered is left out, and an order with no profile offers none', function () {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile);
    Stores::for('a')->addVersion($profile, Profiles::set(Profiles::example(), 'manual_charges.0.offered', false));

    expect(array_column(adminCharges()->offered(Database::order('a')), 'key'))->toBe(['entered']);

    Database::fresh();
    Database::seed();

    expect(adminCharges()->offered(Database::order('a')))->toBe([]);
});

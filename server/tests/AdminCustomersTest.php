<?php

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\Customers;
use Fleetbase\ExtendedServiceRates\Admin\Profiles;
use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;
use Fleetbase\ExtendedServiceRates\Tests\Support\Subjects;

// The admin page's customers: each customer of a profile, and for one customer its overrides next
// to the global values, its stale marks, and its rate lists and rows. Read-only: overrides and rate lists
// change only through a loader.

beforeEach(function () {
    Database::fresh();
    Database::seed();
});

function adminCustomers(string $company = 'a'): Customers
{
    return new Customers(Database::company($company), static fn () => new DateTimeImmutable(Stores::NOW));
}

test('the list shows each customer of the profile with its name and counts', function () {
    $profile = Stores::profile('a');
    $first   = Stores::customer('a', $profile, [
        'fees.heavy.minimum'               => 500,
        'subtotal_fees.percent.percentage' => 900,
    ]);
    Stores::rateList('a', $first, 'North');
    Stores::rateList('a', $first, 'South');
    Stores::for('a')->saveCustomer(Database::customer('a', 2), $profile);

    $page = adminCustomers()->list('main');

    expect($page['total'])->toBe(2)
        ->and($page['page'])->toBe(1)
        ->and($page['customers'][0])->toMatchArray([
            'uuid'            => $first->uuid,
            'name'            => 'Customer a 1',
            'overrides'       => 2,
            'rate_lists'      => 2,
            'problems'        => null,
        ])
        ->and($page['customers'][1])->toMatchArray(['name' => 'Customer a 2', 'overrides' => 0, 'rate_lists' => 0]);
});

test('the list is paged and ordered by name', function () {
    $profile = Stores::profile('a');
    Stores::for('a')->saveCustomer(Database::customer('a', 2), $profile);
    Stores::customer('a', $profile);

    $page = adminCustomers()->list('main', 2, 1);

    expect($page)->toMatchArray(['total' => 2, 'page' => 2, 'per_page' => 1])
        ->and(array_column($page['customers'], 'name'))->toBe(['Customer a 2']);
});

test('the list can be filtered by name, by problems, and sorted either way', function () {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile, ['fees.heavy.minimum' => 500]);
    Stores::for('a')->saveCustomer(Database::customer('a', 2), $profile);
    Stores::for('a')->addVersion($profile, Stores::withoutFee('heavy'), null, 1, true);
    Stores::for('a')->saveCustomer(Database::customer('a', 2), $profile);
    $names = static fn (array $page): array => array_column($page['customers'], 'name');

    $matching = adminCustomers()->list('main', query: ' A 2 ');
    $problems = adminCustomers()->list('main', stale: true);
    $backward = adminCustomers()->list('main', sort: '-name');

    expect($names($matching))->toBe(['Customer a 2'])->and($matching['total'])->toBe(1)
        ->and($names($problems))->toBe(['Customer a 1'])->and($problems['total'])->toBe(1)
        ->and($names($backward))->toBe(['Customer a 2', 'Customer a 1'])
        ->and($names(adminCustomers()->list('main', sort: 'nonsense')))->toBe(['Customer a 1', 'Customer a 2'])
        ->and(adminCustomers()->list('main', query: 'nobody'))->toMatchArray(['customers' => [], 'total' => 0, 'page' => 1])
        ->and($names(adminCustomers()->list('main', 1, 1, 'customer', false, '-name')))->toBe(['Customer a 2']);
});

test('a page past the last is the last, however large', function () {
    $profile = Stores::profile('a');
    Stores::for('a')->saveCustomer(Database::customer('a', 2), $profile);
    Stores::customer('a', $profile);

    $page = adminCustomers()->list('main', PHP_INT_MAX, 1);

    expect($page)->toMatchArray(['total' => 2, 'page' => 2])
        ->and(array_column($page['customers'], 'name'))->toBe(['Customer a 2']);
});

test('a stale customer shows its problems in the list', function () {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile, ['fees.heavy.minimum' => 500]);
    Stores::for('a')->addVersion($profile, Stores::withoutFee('heavy'), null, 1, true);

    $listed = adminCustomers()->list('main')['customers'][0];

    expect($listed['checked_version'])->toBe(2)
        ->and($listed['problems'][0]['path'])->toBe('fees.heavy.minimum');
});

test('one customer shows each override next to the global value and the change in effect', function () {
    $profile  = Stores::profile('a');
    $customer = Stores::customer('a', $profile, [
        'subtotal_fees.percent.percentage' => 900,
        'allowed_rating_methods'            => ['tiered'],
    ]);
    $store    = Stores::for('a', '2026-11-02T12:00:00Z');
    $store->addDatedChange($profile, 'subtotal_fees.percent.percentage', 1300, '2026-12-01');

    $later = new Customers(Database::company('a'), static fn () => new DateTimeImmutable('2026-12-05T12:00:00Z'));
    $shown = $later->show($customer->uuid);

    expect($shown)->toMatchArray(['uuid' => $customer->uuid, 'name' => 'Customer a 1'])
        ->and($shown['profile']['key'])->toBe('main')
        ->and($shown['overrides'])->toBe([
            [
                'path'    => 'allowed_rating_methods',
                'value'   => ['tiered'],
                'default' => null,
                'change'  => null,
            ],
            [
                'path'    => 'subtotal_fees.percent.percentage',
                'value'   => 900,
                'default' => 1100,
                'change'  => ['value' => 1300, 'effective_from' => '2026-12-01'],
            ],
        ]);
});

test('one customer shows its rate lists and their rows', function () {
    $profile       = Stores::profile('a');
    $customer      = Stores::customer('a', $profile);
    $rateList      = Stores::rateList('a', $customer, 'North');
    Stores::for('a')->saveRows($rateList, 'rows', [['values' => Stores::row('R2')], ['values' => Stores::row('R1')]]);

    $shown      = adminCustomers()->show($customer->uuid);
    $rateLists  = $shown['rate_lists'];

    expect($rateLists)->toHaveCount(1)
        ->and($rateLists[0]['label'])->toBe('North')
        ->and($shown['profile']['columns']['rows'])->toBe([
            'code'           => 'text',
            'first'          => 'money',
            'second'         => 'money',
            'third'          => 'money',
            'separate_price' => 'money',
        ])
        ->and(array_column($rateLists[0]['rows'], 'key_values'))->toBe([['R1'], ['R2']])
        ->and($rateLists[0]['rows'][0])
        ->toMatchArray(['table_key' => 'rows', 'values' => Stores::row('R1'), 'problems' => null]);
});

test('another company\'s profile or customer is not found', function () {
    $other = Stores::customer('b');
    Stores::profile('a', null, 'own');

    foreach ([fn () => adminCustomers()->list('main'), fn () => adminCustomers()->show($other->uuid)] as $call) {
        try {
            $call();
            $this->fail('not refused');
        } catch (AdminRefused $refused) {
            expect($refused->status)->toBe(404);
        }
    }
});

test('saving a customer puts a Fleet-Ops customer on the profile with its overrides, and a rerun updates it', function () {
    $profile = Stores::profile('a');
    $contact = Database::customer('a', 2);

    $saved = adminCustomers()->save($contact, 'main', ['fees.heavy.minimum' => 500]);
    $again = adminCustomers()->save($contact, 'main', ['fees.heavy.minimum' => 600]);

    expect($saved)->toMatchArray(['customer_uuid' => $contact, 'name' => 'Customer a 2'])
        ->and($saved['overrides'])->toHaveCount(1)
        ->and($again['uuid'])->toBe($saved['uuid'])
        ->and($again['overrides'][0]['value'])->toBe(600)
        ->and(Customer::ofCompany(Database::company('a'))->where('profile_uuid', $profile->uuid)->count())->toBe(1);
});

test('saving a customer without overrides keeps the stored ones', function () {
    Stores::profile('a');
    $contact = Database::customer('a', 2);
    adminCustomers()->save($contact, 'main', ['fees.heavy.minimum' => 500]);

    $kept = adminCustomers()->save($contact, 'main', null);

    expect($kept['overrides'])->toHaveCount(1);
});

test('saving a customer refuses an unknown profile, a contact that is not a customer and another company\'s', function () {
    Stores::profile('a');
    Stores::profile('b');
    $cases = [
        [fn () => adminCustomers()->save(Database::customer('a'), 'missing', []), 404, null],
        [fn () => adminCustomers()->save(Database::contact('a'), 'main', []), 422, 'customer_uuid'],
        [fn () => adminCustomers()->save(Database::customer('b'), 'main', []), 422, 'customer_uuid'],
    ];

    foreach ($cases as [$call, $status, $path]) {
        try {
            $call();
            $this->fail('not refused');
        } catch (AdminRefused $refused) {
            expect($refused->status)->toBe($status)
                ->and($refused->body['problems'][0]['path'] ?? null)->toBe($path);
        }
    }
});

test('saving a customer refuses an override a slip from the global value unless it is confirmed', function () {
    Stores::profile('a');
    $contact = Database::customer('a');

    try {
        adminCustomers()->save($contact, 'main', ['subtotal_fees.percent.percentage' => 11]);
        $this->fail('not refused');
    } catch (AdminRefused $refused) {
        expect($refused->body['refused'])->toBe('large-change');
    }

    $saved = adminCustomers()->save($contact, 'main', ['subtotal_fees.percent.percentage' => 11], true);

    expect($saved['overrides'][0]['value'])->toBe(11);
});

test('a customer with no profile is on the default: listed, counted, shown and savable with overrides alone', function () {
    $profile = Stores::profile('a');
    Subjects::settings('a', $profile->uuid);
    $other   = Stores::profile('a', null, 'other');
    $contact = Database::customer('a', 2);

    $saved = adminCustomers()->save($contact, null, ['fees.heavy.minimum' => 500]);
    $page  = adminCustomers()->list('main');

    expect($saved)->toMatchArray(['customer_uuid' => $contact, 'uses_default' => true])
        ->and($saved['profile']['key'])->toBe('main')
        ->and($saved['overrides'])->toHaveCount(1)
        ->and($page['total'])->toBe(1)
        ->and($page['customers'][0])->toMatchArray(['uses_default' => true, 'profile' => null, 'overrides' => 1])
        ->and(adminCustomers()->list('other')['total'])->toBe(0)
        ->and(Customer::firstOf(Customer::ofCompany(Database::company('a')))->profile_uuid)->toBeNull();
    Stores::for('a')->saveCustomer(Database::customer('a'), $other);
    $counts = array_column((new Profiles(Database::company('a')))->list(), 'customers', 'key');
    expect($counts)->toBe(['main' => 1, 'other' => 1]);
});

test('a customer with its own profile shows it in the list', function () {
    Stores::customer('a');

    expect(adminCustomers()->list('main')['customers'][0])->toMatchArray(['uses_default' => false, 'profile' => 'main']);
});

test('saving a customer with no profile needs a default profile', function () {
    Stores::profile('a');

    $refusal = adminRefusal(fn () => adminCustomers()->save(Database::customer('a'), null, []));

    expect($refusal['status'])->toBe(422)
        ->and($refusal['problems'][0]['key'])->toBe('extended-service-rates.store.no-default-profile');
});

test('finding a customer to add shows where each one is now', function () {
    $profile = Stores::profile('a');
    $other   = Stores::profile('a', null, 'other');
    Stores::for('a')->saveCustomer(Database::customer('a', 1), $profile);
    Stores::for('a')->saveCustomer(Database::customer('a', 2), $other);

    $found = adminCustomers()->find('main', 'CUSTOMER');

    expect($found)->toBe([
        ['uuid' => Database::customer('a', 1), 'name' => 'Customer a 1', 'where' => 'here', 'profile' => 'main'],
        ['uuid' => Database::customer('a', 2), 'name' => 'Customer a 2', 'where' => 'other', 'profile' => 'other'],
    ])->and(adminCustomers()->find('main', 'a 2'))->toHaveCount(1)
        ->and(adminCustomers()->find('main', 'nobody'))->toBe([]);
});

test('a customer with no record is on the company default, and the contacts that are not customers are not found', function () {
    Stores::profile('a');
    $found = adminCustomers()->find('main', '');

    expect(array_column($found, 'where'))->toBe(['default', 'default'])
        ->and(array_column($found, 'name'))->toBe(['Customer a 1', 'Customer a 2'])
        ->and(array_column($found, 'profile'))->toBe([null, null]);
});

test('on the default profile a customer with no record can be added, and is then on the default without a profile of its own', function () {
    $profile = Stores::profile('a');
    Subjects::settings('a', $profile->uuid);
    Stores::for('a')->saveCustomer(Database::customer('a', 2), null);

    $found = adminCustomers()->find('main', '');

    expect(array_column($found, 'where'))->toBe(['default', 'here']);

    $saved = adminCustomers()->save(Database::customer('a', 1), 'main', null);

    expect($saved['uses_default'])->toBeTrue()
        ->and(array_column(adminCustomers()->find('main', ''), 'where'))->toBe(['here', 'here']);
});

test('another company\'s customers are never found, and an unknown profile is refused', function () {
    Stores::profile('a');
    Stores::profile('b');

    expect(array_column(adminCustomers('b')->find('main', ''), 'name'))->toBe(['Customer b 1', 'Customer b 2']);
    expect(fn () => adminCustomers()->find('missing', ''))->toThrow(AdminRefused::class);
});

test('a customer cannot be put on an archived profile', function () {
    $profile = Stores::profile('a');
    Stores::for('a')->archiveProfile($profile, true);

    expect(Stores::refusal(fn () => Stores::for('a')->saveCustomer(Database::customer('a'), $profile)))->toBe(['profile-archived']);
});

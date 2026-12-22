<?php

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\Charges;
use Fleetbase\ExtendedServiceRates\Admin\OrderRatings;
use Fleetbase\ExtendedServiceRates\Billing\BatchInvoice;
use Fleetbase\ExtendedServiceRates\Billing\BillingPeriod;
use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Models\ManualCharge;
use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsOrderSource;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsQuoteSink;
use Fleetbase\ExtendedServiceRates\Orders\PriceOrder;
use Fleetbase\ExtendedServiceRates\Store\BatchStore;
use Fleetbase\ExtendedServiceRates\Store\StoreRefused;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\FakeInvoices;
use Fleetbase\ExtendedServiceRates\Tests\Support\FleetOpsDoubles;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;
use Illuminate\Database\Capsule\Manager as Capsule;

// A batch-billed customer's order is priced but no quote is bought, so Ledger makes no invoice for
// it. Its lines, and charges added later, wait for the customer's next batch.

beforeEach(function () {
    Database::fresh();
    Database::seed();
    FleetOpsDoubles::tables();
    FleetOpsDoubles::order('a', ['status' => 'completed', 'scheduled_at' => '2027-03-05 10:00:00']);
    $this->company  = Database::company('a');
    $this->customer = Database::customer('a');
    $this->order    = Database::order('a');
    $this->ledger   = new FakeInvoices();
    $this->row      = Stores::customer('a');
    $this->priced   = FleetOpsDoubles::priced();
    $this->price    = function (?string $schedule = 'monthly') {
        Customer::ofCompany($this->company)->whereKey($this->row->uuid)->update(['billing_schedule' => $schedule]);
        $sink = new FleetOpsQuoteSink(FleetOpsDoubles::QUOTE, FleetOpsDoubles::ITEM, FleetOpsDoubles::ORDER);

        return (new PriceOrder(new FleetOpsOrderSource(), FleetOpsDoubles::pricer(fn () => $this->priced), $sink))->handle($this->company, $this->order);
    };
    $this->store = new BatchStore($this->company, $this->ledger);
});

function march2027(int $month = 3): BillingPeriod
{
    return BillingPeriod::containing(new DateTimeImmutable("2027-0$month-10"));
}

/** A charge as Admin\Charges stores it when the order has no invoice of its own. */
function lateCharge(object $test, string $added = '2027-03-06 09:00:00', int $amount = 500, string $key = 'waiting'): string
{
    $version = Capsule::table('extended_service_rates_profile_versions')->value('uuid');

    return ManualCharge::createWith([
        'company_uuid' => $test->company, 'order_uuid' => $test->order, 'charge_key' => $key, 'product' => 'p',
        'amount'       => $amount, 'profile_version_uuid' => $version, 'line_name' => 'Waiting', 'added_at' => $added,
    ])->uuid;
}

function invoiceFor(object $test, int $month = 3): BatchInvoice
{
    $found = $test->store->collect($test->customer, march2027($month));

    return BatchInvoice::build(march2027($month), $found['shipments'], [], 'USD', $found['charges']);
}

function totals(BatchInvoice $invoice): array
{
    return array_map(fn (array $l) => [$l['name'], $l['quantity'], $l['amount']], $invoice->lines);
}

test('a batch customer\'s order is priced without buying a quote', function () {
    $row = ($this->price)();

    expect($row->status)->toBe('priced')
        ->and($row->quote_uuid)->toBeNull()
        ->and(Capsule::table('service_quotes')->count())->toBe(0)
        ->and(FleetOpsDoubles::ORDER::$purchases)->toBe([])
        ->and($row->batch_lines[0]['amount'])->toBe(5400)
        ->and(($this->price)()->uuid)->toBe($row->uuid)
        ->and(OrderRating::query()->count())->toBe(1);
});

test('without a billing schedule the quote is bought, as before', function () {
    $row = ($this->price)(null);

    expect($row->quote_uuid)->not->toBeNull()->and($row->batch_lines)->toBeNull()->and(FleetOpsDoubles::ORDER::$purchases)->toHaveCount(1);
});

test('the order card shows a batch order\'s price', function () {
    ($this->price)();

    expect((new OrderRatings($this->company))->show($this->order)['quote'])
        ->toMatchArray(['amount' => 5400, 'currency' => 'USD', 'lines' => [['name' => 'Base', 'code' => 'BASE', 'amount' => 5400]]]);
});

test('completed orders are collected and billed once', function () {
    ($this->price)();
    $this->store->bill($this->customer, 'Contact', invoiceFor($this));

    expect($this->ledger->calls[0][4][0]['amount'])->toBe(5400)
        ->and(invoiceFor($this, 4)->lines)->toBe([]);
});

test('an order that is not completed is left for later', function (string $status) {
    ($this->price)();
    Capsule::table('orders')->where('uuid', $this->order)->update(['status' => $status]);

    expect(invoiceFor($this)->lines)->toBe([]);
})->with(['created', 'canceled']);

test('a charge added after the order was billed goes on the next period', function () {
    ($this->price)();
    $this->store->bill($this->customer, 'Contact', invoiceFor($this));
    $charge = lateCharge($this, '2027-04-02 09:00:00');
    $next   = invoiceFor($this, 4);

    expect(totals($next))->toBe([['Waiting', 1, 500]])->and($next->charges)->toBe([$charge]);
    $this->store->bill($this->customer, 'Contact', $next);
    expect(invoiceFor($this, 5)->lines)->toBe([])
        ->and(ManualCharge::ofCompany($this->company)->whereKey($charge)->value('invoice_uuid'))->toBe('batch-invoice');
});

test('a late charge dated before a billed period ended is billed with the following one', function () {
    ($this->price)();
    $this->store->bill($this->customer, 'Contact', invoiceFor($this));
    lateCharge($this, '2027-03-30 09:00:00');

    expect(totals(invoiceFor($this, 4)))->toBe([['Waiting', 1, 500]]);
});

test('voiding the draft frees its late charges too', function () {
    ($this->price)();
    lateCharge($this);
    $this->store->bill($this->customer, 'Contact', invoiceFor($this));
    $this->ledger->statuses['batch-invoice'] = 'void';

    expect(totals(invoiceFor($this)))->toBe([['Base', 2, 5400], ['Waiting', 1, 500]])
        ->and($this->store->bill($this->customer, 'Contact', invoiceFor($this)))->toBe('batch-invoice');
});

test('a removed charge is not billed, also when it was part of the price', function () {
    $charge                             = lateCharge($this);
    $this->priced['charges']            = [$charge];
    $this->priced['quote']['lines'][]   = ['product' => 'p', 'billing_code' => 'WAIT', 'name' => 'Waiting', 'quantity' => 1, 'unit_amount' => 500, 'amount' => 500, 'sources' => ['manual_charge:waiting']];
    ($this->price)();

    expect(totals(invoiceFor($this)))->toBe([['Base', 2, 5400], ['Waiting', 1, 500]])->and(invoiceFor($this)->charges)->toBe([]);

    ManualCharge::ofCompany($this->company)->whereKey($charge)->update(['removed_at' => '2027-03-07 00:00:00']);
    expect(totals(invoiceFor($this)))->toBe([['Base', 2, 5400]]);
});

test('a charge on an order that invoiced on its own is left alone', function () {
    ($this->price)(null);
    lateCharge($this);

    expect(invoiceFor($this)->lines)->toBe([]);
});

test('a charge claimed by someone else in the meantime stops the batch', function () {
    ($this->price)();
    lateCharge($this);
    $invoice = invoiceFor($this);
    ManualCharge::ofCompany($this->company)->update(['invoice_uuid' => 'another']);

    expect(fn () => $this->store->bill($this->customer, 'Contact', $invoice))->toThrow(StoreRefused::class)
        ->and(Capsule::table('extended_service_rates_batches')->count())->toBe(0);
});

test('an order whose config completes with another status is collected', function () {
    ($this->price)();
    Capsule::table('order_configs')->insert(['uuid' => 'cfg', 'company_uuid' => $this->company, 'meta' => json_encode(['lifecycle' => ['completed' => 'delivered']])]);
    Capsule::table('orders')->where('uuid', $this->order)->update(['status' => 'delivered', 'order_config_uuid' => 'cfg']);

    expect(totals(invoiceFor($this)))->toBe([['Base', 2, 5400]]);
});

test('an order that got its own invoice since is left out, not blocking the batch', function () {
    ($this->price)();
    $this->ledger->invoiced = [$this->order];

    expect(invoiceFor($this)->lines)->toBe([]);
});

test('order times are read in the application time zone', function () {
    Illuminate\Container\Container::getInstance()['config']->set('app.timezone', 'Europe/Berlin');
    ($this->price)();
    Capsule::table('orders')->where('uuid', $this->order)->update(['scheduled_at' => '2027-03-31 23:30:00']);
    $march = BillingPeriod::containing(new DateTimeImmutable('2027-03-10', new DateTimeZone('Europe/Berlin')));

    expect($this->store->collect($this->customer, $march)['shipments'])->toHaveCount(1);
});

test('a billed charge that was part of the price can no longer be removed', function () {
    $charge                  = lateCharge($this);
    $this->priced['charges'] = [$charge];
    ($this->price)();
    $this->store->bill($this->customer, 'Contact', invoiceFor($this));

    expect(ManualCharge::ofCompany($this->company)->whereKey($charge)->value('invoice_uuid'))->toBe('batch-invoice')
        ->and(fn () => (new Charges($this->company, null, $this->ledger))->remove($charge, null))->toThrow(AdminRefused::class);
});

test('after the draft is voided its charge can be removed and is not billed again', function () {
    ($this->price)();
    $charge = lateCharge($this);
    $this->store->bill($this->customer, 'Contact', invoiceFor($this));
    $this->ledger->statuses['batch-invoice'] = 'void';

    (new Charges($this->company, null, $this->ledger))->remove($charge, null);
    expect(totals(invoiceFor($this)))->toBe([['Base', 2, 5400]]);
});

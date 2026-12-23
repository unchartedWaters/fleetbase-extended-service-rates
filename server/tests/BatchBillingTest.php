<?php

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\Charges;
use Fleetbase\ExtendedServiceRates\Admin\OrderRatings;
use Fleetbase\ExtendedServiceRates\Billing\BatchInvoice;
use Fleetbase\ExtendedServiceRates\Billing\BillingPeriod;
use Fleetbase\ExtendedServiceRates\Invoices\BatchGuard;
use Fleetbase\ExtendedServiceRates\Invoices\LateCharges;
use Fleetbase\ExtendedServiceRates\Models\Batch;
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

        return (new PriceOrder(new FleetOpsOrderSource(), FleetOpsDoubles::pricer(fn () => $this->priced), $sink, null, $this->ledger))->handle($this->company, $this->order);
    };
    $sink        = new FleetOpsQuoteSink(FleetOpsDoubles::QUOTE, FleetOpsDoubles::ITEM, FleetOpsDoubles::ORDER);
    $this->store = new BatchStore($this->company, $this->ledger, new PriceOrder(new FleetOpsOrderSource(), FleetOpsDoubles::pricer(fn () => $this->priced), $sink, null, $this->ledger));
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

    expect($this->ledger->calls[1][4][0]['amount'])->toBe(5400)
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

// The customer portal, the public API and a built-in Fleet-Ops quote all buy a quote the provisional
// price can't stop. Each ends in a Ledger invoice for the order. That invoice is voided, or refused,
// only once the order is safely on the batch, so an order is never left unbilled.
function orderInvoice(object $test, array $with = []): object
{
    return (object) ($with + ['company_uuid' => $test->company, 'order_uuid' => $test->order, 'customer_uuid' => $test->customer]);
}

test('an order on the batch gets no new invoice of its own, however its quote was bought', function () {
    ($this->price)();

    expect(fn () => BatchGuard::creating(orderInvoice($this), $this->ledger))->toThrow(RuntimeException::class, 'billed by the period');
});

test('an order not yet on the batch is invoiced, so it cannot go unbilled', function () {
    Customer::ofCompany($this->company)->whereKey($this->row->uuid)->update(['billing_schedule' => 'monthly']);

    BatchGuard::creating(orderInvoice($this), $this->ledger);
})->throwsNoExceptions();

test('other invoices are left alone', function (string $case) {
    ($this->price)();
    $with = [];
    if ($case === 'no schedule any more') {
        Customer::ofCompany($this->company)->whereKey($this->row->uuid)->update(['billing_schedule' => null]);
    } elseif ($case === 'the batch invoice') {
        $with = ['order_uuid' => null];
    } elseif ($case === 'another customer') {
        $with = ['customer_uuid' => 'someone-else'];
    } else {
        $this->ledger->invoiced = [$this->order];
    }

    BatchGuard::creating(orderInvoice($this, $with), $this->ledger);
})->with(['no schedule any more', 'the batch invoice', 'another customer', 'the order already has its own invoice'])->throwsNoExceptions();

test('putting an order on the batch voids the draft invoice its purchase made', function () {
    ($this->price)();

    expect($this->ledger->calls)->toBe([['voidDrafts', $this->order]]);
});

test('an order billed on its own keeps its draft', function () {
    ($this->price)(null);

    expect($this->ledger->calls)->toBe([]);
});

test('a draft that cannot be voided leaves the order priced, to be billed on its own', function () {
    $this->ledger->broken = true;

    expect(($this->price)()->batch_lines)->not->toBeNull();
});

test('a late charge on a batch order whose draft was voided waits for the batch', function () {
    ($this->price)();
    $ledger = new FakeInvoices(['uuid' => 'i', 'status' => 'void', 'currency' => 'CAD']);

    expect((new LateCharges($ledger))->bill($this->company, $this->order, 'Waiting', 500))->toBeNull()
        ->and($ledger->calls)->toBe([]);
});

test('a batch customer\'s order that already bought a quote is still priced for the batch', function () {
    FleetOpsDoubles::ORDER::query()->where('uuid', $this->order)->update(['purchase_rate_uuid' => 'bought']);

    $row = ($this->price)();

    expect($row->batch_lines)->not->toBeNull()->and(FleetOpsDoubles::ORDER::$purchases)->toBe([]);
});

// The customer portal takes payment first: that purchase rate keeps the Stripe session, and creating
// the order then buys the same quote again, with a draft invoice that says nothing about the payment.
test('an order paid at checkout is not billed a second time by the batch', function () {
    foreach (['paid' => '{"stripe_checkout_session_id":"cs_1"}', 'of-the-order' => null] as $uuid => $meta) {
        Capsule::table('purchase_rates')->insert(['uuid' => $uuid, 'company_uuid' => $this->company, 'service_quote_uuid' => 'q', 'meta' => $meta]);
    }
    FleetOpsDoubles::ORDER::query()->where('uuid', $this->order)->update(['purchase_rate_uuid' => 'of-the-order']);

    $row = ($this->price)();

    expect($row->batch_lines)->toBeNull()->and($this->ledger->calls)->toBe([])->and(invoiceFor($this)->lines)->toBe([]);
});

// The customer API (POST customers/orders) fires no OrderReady, so its orders are priced here.
function collecting(object $test, ?string $schedule = 'monthly'): BatchStore
{
    Customer::ofCompany($test->company)->whereKey($test->row->uuid)->update(['billing_schedule' => $schedule]);
    $sink = new FleetOpsQuoteSink(FleetOpsDoubles::QUOTE, FleetOpsDoubles::ITEM, FleetOpsDoubles::ORDER);

    return new BatchStore($test->company, $test->ledger, new PriceOrder(new FleetOpsOrderSource(), FleetOpsDoubles::pricer(fn () => $test->priced), $sink, null, $test->ledger));
}

test('a completed order that was never priced joins the batch when it is collected', function () {
    $found = collecting($this)->collect($this->customer, march2027());

    expect(array_column($found['shipments'], 'id'))->toBe([$this->order])
        ->and($this->ledger->calls)->toBe([['voidDrafts', $this->order]]);
});

test('collecting prices nothing for a customer billed per order, or for an order from before the period', function (?string $schedule, int $month) {
    $found = collecting($this, $schedule)->collect($this->customer, march2027($month));

    expect($found['shipments'])->toBe([])
        ->and($this->ledger->calls)->toBe([])
        ->and(FleetOpsDoubles::ORDER::$purchases)->toBe([]);
})->with([[null, 3], ['monthly', 4]]);

test('once a customer has a batch, an order completed after its period closed is still priced', function () {
    // February's batch exists, so March onwards is billed by the period, and April collects March's straggler.
    Batch::createWith(['company_uuid' => $this->company, 'customer_uuid' => $this->customer, 'period_start' => '2027-03-01', 'period_end' => '2027-04-01', 'currency' => 'USD', 'total' => 0, 'lines' => []]);

    expect(array_column(collecting($this)->collect($this->customer, march2027(4))['shipments'], 'id'))->toBe([$this->order]);
});

test('an order whose pricing failed is tried again when the batch is collected', function () {
    OrderRating::createWith(['company_uuid' => $this->company, 'order_uuid' => $this->order, 'status' => OrderRating::FAILED, 'problem_key' => 'x']);

    expect(array_column(collecting($this)->collect($this->customer, march2027())['shipments'], 'id'))->toBe([$this->order]);
});

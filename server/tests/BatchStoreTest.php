<?php

use Fleetbase\ExtendedServiceRates\Billing\BatchInvoice;
use Fleetbase\ExtendedServiceRates\Billing\BillingPeriod;
use Fleetbase\ExtendedServiceRates\Store\BatchStore;
use Fleetbase\ExtendedServiceRates\Store\StoreRefused;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\FakeInvoices;
use Illuminate\Database\Capsule\Manager as Capsule;

// What is already billed is remembered, so a shipment is billed once and a period's fixed fees are
// added once; the invoice goes to Ledger as a draft in the same transaction.

const BATCH_TYPE = 'Fleetbase\\FleetOps\\Models\\Contact';

beforeEach(function () {
    Database::fresh();
    Database::seed();
    $this->ledger = new FakeInvoices();
});

function batchOrder(string $uuid, string $company = 'a', int $customer = 1): string
{
    Capsule::table('orders')->insert([
        'uuid'          => $uuid,
        'company_uuid'  => Database::company($company),
        'customer_uuid' => Database::customer($company, $customer),
        'customer_type' => BATCH_TYPE,
    ]);

    return $uuid;
}

function batchOf(array $orders, string $month = '2027-03', array $fees = [], string $schedule = 'monthly', int $unit = 1100): BatchInvoice
{
    $shipments = array_map(fn (string $id) => [
        'id'       => $id,
        'at'       => new DateTimeImmutable("$month-02"),
        'currency' => 'CAD',
        'lines'    => [['billing_code' => 'CITY', 'name' => 'Parcels', 'quantity' => 2, 'unit_amount' => $unit, 'sources' => ['fee:parcels']]],
    ], $orders);

    return BatchInvoice::build(BillingPeriod::containing(new DateTimeImmutable("$month-10"), $schedule), $shipments, $fees, 'CAD');
}

function bill(BatchInvoice $invoice, FakeInvoices $ledger, int $customer = 1): ?string
{
    return (new BatchStore(Database::company('a'), $ledger))->bill(Database::customer('a', $customer), BATCH_TYPE, $invoice);
}

const RETAINER = ['billing_code' => 'RET', 'name' => 'Retainer', 'amount' => 500];

test('billing hands Ledger the lines and remembers the shipments', function () {
    $id = bill(batchOf([batchOrder('o1'), batchOrder('o2')], fees: [RETAINER]), $this->ledger);

    expect($id)->toBe('batch-invoice')
        ->and($this->ledger->calls)->toBe([['openBatch', Database::customer('a'), 'CAD', 'Services from 2027-03-01 to 2027-03-31', [
            ['billing_code' => 'CITY', 'name' => 'Parcels', 'quantity' => 4, 'unit_amount' => 1100, 'amount' => 4400],
            ['billing_code' => 'RET', 'name' => 'Retainer', 'quantity' => 1, 'unit_amount' => 500, 'amount' => 500],
        ]]])
        ->and(Capsule::table('extended_service_rates_batches')->value('invoice_uuid'))->toBe('batch-invoice')
        ->and((new BatchStore(Database::company('a'), $this->ledger))->unbilled(['o1', 'o2', 'o3']))->toBe(['o3']);
});

test('a shipment is never billed twice, even in a later period', function () {
    bill(batchOf([batchOrder('o1')]), $this->ledger);

    expect(fn () => bill(batchOf(['o1'], '2027-04'), $this->ledger))->toThrow(StoreRefused::class)
        ->and($this->ledger->calls)->toHaveCount(1);
});

test('a period is billed once, also under another schedule, so fixed fees are not added twice', function () {
    bill(batchOf([], fees: [RETAINER]), $this->ledger);

    expect(fn () => bill(batchOf([], fees: [RETAINER]), $this->ledger))->toThrow(StoreRefused::class)
        ->and(fn () => bill(batchOf([], fees: [RETAINER], schedule: 'weekly'), $this->ledger))->toThrow(StoreRefused::class)
        ->and($this->ledger->calls)->toHaveCount(1);
});

test('the next period and another customer are separate', function () {
    bill(batchOf([], fees: [RETAINER]), $this->ledger);
    bill(batchOf([], '2027-04', [RETAINER]), $this->ledger);
    bill(batchOf([], fees: [RETAINER]), $this->ledger, 2);

    expect($this->ledger->calls)->toHaveCount(3);
});

test('when Ledger fails nothing is marked billed, so it can be run again', function () {
    $invoice              = batchOf([batchOrder('o1')]);
    $this->ledger->broken = true;

    expect(fn () => bill($invoice, $this->ledger))->toThrow(RuntimeException::class)
        ->and(Capsule::table('extended_service_rates_batches')->count())->toBe(0)
        ->and(Capsule::table('extended_service_rates_batch_shipments')->count())->toBe(0);

    $this->ledger->broken = false;
    expect(bill($invoice, $this->ledger))->toBe('batch-invoice');
});

test('another customer\'s or company\'s order is refused', function () {
    batchOrder('theirs', 'a', 2);
    batchOrder('foreign', 'b');

    expect(fn () => bill(batchOf(['theirs']), $this->ledger))->toThrow(StoreRefused::class)
        ->and(fn () => bill(batchOf(['foreign']), $this->ledger))->toThrow(StoreRefused::class)
        ->and(fn () => bill(batchOf(['missing']), $this->ledger))->toThrow(StoreRefused::class)
        ->and($this->ledger->calls)->toBe([]);
});

test('an order with a live invoice of its own is refused', function () {
    $this->ledger->invoiced = ['o1'];

    expect(fn () => bill(batchOf([batchOrder('o1')]), $this->ledger))->toThrow(StoreRefused::class)->and($this->ledger->calls)->toBe([]);
});

test('a customer of another company, or a contact that is no customer, is refused', function () {
    foreach ([Database::customer('b'), Database::contact('a')] as $customer) {
        expect(fn () => (new BatchStore(Database::company('a'), $this->ledger))->bill($customer, BATCH_TYPE, batchOf([], fees: [RETAINER])))
            ->toThrow(StoreRefused::class);
    }
    expect($this->ledger->calls)->toBe([]);
});

test('voiding or deleting the draft lets the period and its orders be billed again', function (?string $status) {
    $invoice = batchOf([batchOrder('o1')], fees: [RETAINER]);
    bill($invoice, $this->ledger);
    $this->ledger->statuses['batch-invoice'] = $status;

    expect((new BatchStore(Database::company('a'), $this->ledger))->unbilled(['o1']))->toBe(['o1'])
        ->and(bill($invoice, $this->ledger))->toBe('batch-invoice')
        ->and(Capsule::table('extended_service_rates_batches')->count())->toBe(1)
        ->and(Capsule::table('extended_service_rates_batch_shipments')->count())->toBe(1);
})->with(['void', 'cancelled', null]);

test('a voided batch releases its orders into a later period too', function () {
    bill(batchOf([batchOrder('o1')]), $this->ledger);
    $this->ledger->statuses['batch-invoice'] = 'void';

    expect(bill(batchOf(['o1'], '2027-04'), $this->ledger))->toBe('batch-invoice')
        ->and(Capsule::table('extended_service_rates_batches')->value('period_start'))->toStartWith('2027-04-01');
});

test('a credit is refused, because Ledger would store it as a charge', function () {
    expect(fn () => bill(batchOf([batchOrder('o1')], unit: -100), $this->ledger))->toThrow(StoreRefused::class);
});

test('with nothing to bill, no invoice is made and the period stays open', function () {
    expect(bill(batchOf([]), $this->ledger))->toBeNull()
        ->and($this->ledger->calls)->toBe([])
        ->and(Capsule::table('extended_service_rates_batches')->count())->toBe(0);
});

<?php

use Fleetbase\ExtendedServiceRates\Billing\BatchInvoice;
use Fleetbase\ExtendedServiceRates\Billing\BillingPeriod;

// A period's shipments, plus the customer's fixed fees, become one invoice. Package prices stay
// per shipment: nothing here prices a package again. Amounts are minor units.

function at(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('America/Edmonton'));
}

function bounds(BillingPeriod $period): array
{
    return [$period->start->format('Y-m-d H:i'), $period->end->format('Y-m-d H:i')];
}

function line(string $code, int $quantity, int $unit, string $source = 'fee:parcels', string $name = 'Parcels'): array
{
    return [
        'product'      => 'PARCEL',
        'billing_code' => $code,
        'name'         => $name,
        'quantity'     => $quantity,
        'unit_amount'  => $unit,
        'amount'       => $quantity * $unit,
        'sources'      => [$source],
    ];
}

function shipment(string $id, string $time, array $lines, string $currency = 'CAD'): array
{
    return ['id' => $id, 'at' => at($time), 'currency' => $currency, 'lines' => $lines];
}

function march(): BillingPeriod
{
    return BillingPeriod::containing(at('2027-03-10 12:00'), 'monthly');
}

function rows(BatchInvoice $invoice): array
{
    return array_map(fn (array $l) => [$l['billing_code'], $l['name'], $l['quantity'], $l['unit_amount'], $l['amount']], $invoice->lines);
}

test('a monthly period runs from the first to the first of the next month', function () {
    expect(bounds(march()))->toBe(['2027-03-01 00:00', '2027-04-01 00:00']);
});

test('twice a month splits after the 15th', function () {
    expect(bounds(BillingPeriod::containing(at('2027-02-15 23:59'), 'semimonthly')))->toBe(['2027-02-01 00:00', '2027-02-16 00:00'])
        ->and(bounds(BillingPeriod::containing(at('2027-02-16 00:00'), 'semimonthly')))->toBe(['2027-02-16 00:00', '2027-03-01 00:00']);
});

test('a weekly period starts on Monday', function () {
    // 2027-03-10 is a Wednesday.
    expect(bounds(BillingPeriod::containing(at('2027-03-10 12:00'), 'weekly')))->toBe(['2027-03-08 00:00', '2027-03-15 00:00']);
});

test('every two weeks counts from the start date, in both directions', function () {
    $anchor = at('2027-03-01 00:00');

    expect(bounds(BillingPeriod::containing(at('2027-03-14 23:00'), 'biweekly', $anchor)))->toBe(['2027-03-01 00:00', '2027-03-15 00:00'])
        ->and(bounds(BillingPeriod::containing(at('2027-03-15 00:00'), 'biweekly', $anchor)))->toBe(['2027-03-15 00:00', '2027-03-29 00:00'])
        ->and(bounds(BillingPeriod::containing(at('2027-02-28 12:00'), 'biweekly', $anchor)))->toBe(['2027-02-15 00:00', '2027-03-01 00:00']);
});

test('the period keeps the customer\'s time zone', function () {
    // 05:00 UTC on 1 April is still 31 March in Edmonton.
    $utc = new DateTimeImmutable('2027-04-01 05:00', new DateTimeZone('UTC'));

    expect(bounds(BillingPeriod::containing($utc->setTimezone(new DateTimeZone('America/Edmonton')), 'monthly')))
        ->toBe(['2027-03-01 00:00', '2027-04-01 00:00']);
});

test('an unknown schedule, or every two weeks without a start date, is refused', function () {
    expect(fn () => BillingPeriod::containing(at('2027-03-10'), 'daily'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BillingPeriod::containing(at('2027-03-10'), 'biweekly'))->toThrow(InvalidArgumentException::class);
});

test('shipment lines add up by billing code, name and price, without repricing', function () {
    $invoice = BatchInvoice::build(march(), [
        shipment('o1', '2027-03-02', [line('CITY', 1, 1100), line('CITY', 2, 600)]),
        shipment('o2', '2027-03-20', [line('CITY', 1, 1100), line('CITY', 4, 600)]),
        shipment('o3', '2027-03-21', [line('NORTH', 1, 1100)]),
    ]);

    expect(rows($invoice))->toBe([
        ['CITY', 'Parcels', 2, 1100, 2200],
        ['CITY', 'Parcels', 6, 600, 3600],
        ['NORTH', 'Parcels', 1, 1100, 1100],
    ])->and($invoice->total)->toBe(6900)->and($invoice->currency)->toBe('CAD')->and($invoice->shipments)->toBe(['o1', 'o2', 'o3']);
});

test('percentage fee lines become one line holding the sum of what each shipment was charged', function () {
    $invoice = BatchInvoice::build(march(), [
        shipment('o1', '2027-03-02', [line('FUEL', 1, 101, 'subtotal_fee:fuel', 'Fuel surcharge (10% of 10.10)')]),
        shipment('o2', '2027-03-03', [line('FUEL', 1, 250, 'subtotal_fee:fuel', 'Fuel surcharge (10% of 25.00)')]),
    ]);

    expect(rows($invoice))->toBe([['FUEL', 'Fuel surcharge', 1, 351, 351]]);
});

test('each fixed fee is added once, on its own line, even with no shipments', function () {
    $invoice = BatchInvoice::build(march(), [], [['billing_code' => 'RETAINER', 'name' => 'Monthly service', 'amount' => 25000]], 'CAD');

    expect(rows($invoice))->toBe([['RETAINER', 'Monthly service', 1, 25000, 25000]])->and($invoice->total)->toBe(25000);
});

test('a late shipment from before the period is billed now; a later one waits', function () {
    $invoice = BatchInvoice::build(march(), [
        shipment('late', '2027-02-27', [line('CITY', 1, 1100)]),
        shipment('next', '2027-04-01 00:00', [line('CITY', 1, 1100)]),
    ]);

    expect($invoice->shipments)->toBe(['late'])->and($invoice->total)->toBe(1100);
});

test('mixed currencies are refused', function () {
    expect(fn () => BatchInvoice::build(march(), [
        shipment('o1', '2027-03-02', [line('CITY', 1, 1100)]),
        shipment('o2', '2027-03-02', [line('CITY', 1, 1100)], 'USD'),
    ]))->toThrow(InvalidArgumentException::class);
});

test('the same shipment twice is refused, so nothing is billed double', function () {
    $one = shipment('o1', '2027-03-02', [line('CITY', 1, 1100)]);

    expect(fn () => BatchInvoice::build(march(), [$one, $one]))->toThrow(InvalidArgumentException::class);
});

test('nothing to bill gives no lines and a zero total', function () {
    $invoice = BatchInvoice::build(march(), []);

    expect($invoice->lines)->toBe([])->and($invoice->total)->toBe(0);
});

test('an amount that is not a whole number of minor units is refused', function () {
    expect(fn () => BatchInvoice::build(march(), [], [['billing_code' => 'R', 'name' => 'Retainer', 'amount' => 100.9]], 'CAD'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BatchInvoice::build(march(), [], [['billing_code' => 'R', 'name' => 'Retainer', 'amount' => null]], 'CAD'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BatchInvoice::build(march(), [shipment('o1', '2027-03-02', [['unit_amount' => '1100'] + line('CITY', 1, 1100)])]))->toThrow(InvalidArgumentException::class);
});

test('fixed fees need their currency named, never assumed from the shipments', function () {
    $fees = [['billing_code' => 'R', 'name' => 'Retainer', 'amount' => 100]];

    expect(fn () => BatchInvoice::build(march(), [], $fees))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BatchInvoice::build(march(), [shipment('o1', '2027-03-02', [line('CITY', 1, 1100)])], $fees))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BatchInvoice::build(march(), [shipment('o1', '2027-03-02', [line('CITY', 1, 1100)])], $fees, 'USD'))->toThrow(InvalidArgumentException::class);
});

test('a surcharge held at its minimum joins the same line as the others', function () {
    $invoice = BatchInvoice::build(march(), [
        shipment('o1', '2027-03-02', [line('FUEL', 1, 100, 'subtotal_fee:fuel', 'Fuel (10% of 10.00)')]),
        shipment('o2', '2027-03-03', [line('FUEL', 1, 500, 'subtotal_fee:fuel', 'Fuel')]),
        shipment('o3', '2027-03-04', [line('FUEL', 1, 500, 'subtotal_fee:fuel', 'Fuel')]),
    ]);

    expect(rows($invoice))->toBe([['FUEL', 'Fuel', 1, 1100, 1100]]);
});

test('a boundary stays at midnight where the clock change skips a midnight', function () {
    // Chile skips midnight on 2024-09-08.
    $date   = new DateTimeImmutable('2024-09-08 12:00', new DateTimeZone('America/Santiago'));
    $period = BillingPeriod::containing($date, 'monthly');

    expect(bounds($period))->toBe(['2024-09-01 00:00', '2024-10-01 00:00'])
        ->and(bounds(BillingPeriod::containing($date->modify('2024-09-03'), 'weekly')))->toBe(['2024-09-02 00:00', '2024-09-09 00:00']);
});

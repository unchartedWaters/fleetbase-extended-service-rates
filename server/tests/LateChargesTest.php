<?php

use Fleetbase\ExtendedServiceRates\Invoices\LateCharges;
use Fleetbase\ExtendedServiceRates\Tests\Support\FakeInvoices;

// A charge added after the order is priced goes on the order's invoice: on the same one while it is
// open, on a new one once it is paid or closed. With no invoice or no Ledger there is nothing to bill.

test('an open invoice gets the charge as a new line', function (string $status) {
    $gateway = new FakeInvoices(['uuid' => 'inv-1', 'status' => $status, 'currency' => 'CAD']);

    $billed = (new LateCharges($gateway))->bill('co', 'order-1', 'Waiting (1.75 h)', 7350);

    expect($billed)->toBe('inv-1')
        ->and($gateway->calls)->toBe([['addLine', 'inv-1', 'Waiting (1.75 h)', 7350]]);
})->with(['draft', 'sent', 'viewed', 'overdue']);

test('a paid or closed invoice is left alone and the charge goes on a new one', function (string $status) {
    $gateway = new FakeInvoices(['uuid' => 'inv-1', 'status' => $status, 'currency' => 'CAD']);

    $billed = (new LateCharges($gateway))->bill('co', 'order-1', 'Waiting (1.75 h)', 7350);

    expect($billed)->toBe('new-invoice')
        ->and($gateway->calls)->toBe([['openNew', 'order-1', 'Waiting (1.75 h)', 7350, 'CAD']]);
})->with(['paid', 'void', 'cancelled', 'refunded']);

test('with no invoice, or no Ledger, nothing is billed', function () {
    $gateway = new FakeInvoices(null);

    expect((new LateCharges($gateway))->bill('co', 'order-1', 'Waiting', 100))->toBeNull()
        ->and($gateway->calls)->toBe([])
        ->and((new LateCharges(null))->bill('co', 'order-1', 'Waiting', 100))->toBeNull();
});

test('there is no Ledger gateway without Ledger', function () {
    expect(class_exists('Fleetbase\\Ledger\\Models\\Invoice'))->toBeFalse()
        ->and(Fleetbase\ExtendedServiceRates\Invoices\LedgerInvoices::make())->toBeNull();
});

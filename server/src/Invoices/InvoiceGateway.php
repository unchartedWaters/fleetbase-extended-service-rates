<?php

declare(strict_types=1);

namespace Fleetbase\ExtendedServiceRates\Invoices;

/**
 * What a charge added after pricing needs from the invoicing system. Ledger's is LedgerInvoices;
 * tests use a fake.
 */
interface InvoiceGateway
{
    /**
     * The order's newest invoice, or null when it has none.
     *
     * @return array{uuid: string, status: string, currency: string}|null
     */
    public function latest(string $company, string $order): ?array;

    /**
     * Adds one line of quantity 1 to the invoice and recalculates its totals.
     */
    public function addLine(string $invoice, string $description, int $amount): void;

    /**
     * Makes a new invoice for the order with that one line, and returns its uuid.
     */
    public function openNew(string $company, string $order, string $description, int $amount, string $currency): string;
}

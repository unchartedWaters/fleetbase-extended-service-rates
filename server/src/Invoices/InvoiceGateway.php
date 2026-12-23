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

    /**
     * Makes a customer's draft invoice for a period, with these lines, and returns its uuid. It is
     * not sent: someone reviews it in the invoicing system first.
     *
     * @param list<array{billing_code: string, name: string, quantity: int, unit_amount: int, amount: int}> $lines
     */
    public function openBatch(string $company, string $customer, string $customerType, string $currency, string $notes, array $lines): string;

    /**
     * Voids the order's draft invoices. Sent and paid ones are left.
     */
    public function voidDrafts(string $company, string $order): void;

    /**
     * The invoice's status, or null when it was deleted.
     */
    public function status(string $company, string $invoice): ?string;

    /**
     * Whether the order has an invoice of its own that isn't void or cancelled.
     */
    public function invoiced(string $company, string $order): bool;
}

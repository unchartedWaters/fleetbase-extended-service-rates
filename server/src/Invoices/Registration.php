<?php

declare(strict_types=1);

namespace Fleetbase\ExtendedServiceRates\Invoices;

/**
 * Called once from the service provider's boot. Ledger is optional: without its model, nothing
 * is observed.
 */
final class Registration
{
    public const ITEM_MODEL = 'Fleetbase\\Ledger\\Models\\InvoiceItem';

    public const INVOICE_MODEL = 'Fleetbase\\Ledger\\Models\\Invoice';

    public static function register(): void
    {
        $invoice = self::INVOICE_MODEL;
        if (class_exists($invoice)) {
            $invoice::creating(static fn (object $new) => BatchGuard::creating($new, LedgerInvoices::make()));
        }
        $model = self::ITEM_MODEL;
        if (class_exists($model)) {
            $model::observe(new InvoiceItemObserver(new ItemEnricher()));
        }
    }
}

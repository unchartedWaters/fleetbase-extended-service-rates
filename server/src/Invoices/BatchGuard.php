<?php

declare(strict_types=1);

namespace Fleetbase\ExtendedServiceRates\Invoices;

use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Models\OrderRating;

/**
 * A customer billed by the period is not invoiced per order. A quote can be bought by several routes
 * (customer portal, public API, repricing), each ending in a Ledger invoice for the order. Once the
 * order is on the batch, a new one is refused. Before that it is allowed (PriceOrder voids the draft
 * when the order joins the batch), so an order that never gets there is still billed.
 */
final class BatchGuard
{
    public static function creating(object $invoice, ?InvoiceGateway $invoices): void
    {
        $company  = $invoice->company_uuid ?? null;
        $customer = $invoice->customer_uuid ?? null;
        $order    = $invoice->order_uuid ?? null;
        if (!is_string($company) || !is_string($customer) || !is_string($order) || !self::batched($company, $customer, $order)
            // billed on its own already, so the batch leaves it out: later invoices are Ledger's business
            || $invoices?->invoiced($company, $order) === true) {
            return;
        }

        // Thrown inside Ledger's transaction, so nothing of the invoice is kept.
        throw new \RuntimeException('This customer is billed by the period, so the order gets no invoice of its own.');
    }

    /** Whether the order's price is waiting for, or already on, its customer's period invoice. */
    public static function batched(string $company, ?string $customer, string $order): bool
    {
        $rating = OrderRating::ofCompany($company)->where('order_uuid', $order);
        $rating->getQuery()->whereNotNull('batch_lines');
        if (!$rating->exists()) {
            return false;
        }
        $schedule = Customer::ofCompany($company);
        $schedule->getQuery()->whereNotNull('billing_schedule');

        return $customer === null || $schedule->where('customer_uuid', $customer)->exists();
    }
}

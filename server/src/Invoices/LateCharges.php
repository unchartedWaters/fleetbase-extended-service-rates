<?php

declare(strict_types=1);

namespace Fleetbase\ExtendedServiceRates\Invoices;

/**
 * Bills a charge added after the order was priced, which has an invoice by then: onto the same
 * invoice while it is open, onto a new one once it is paid or closed, so a settled invoice never
 * changes. Without an invoice or without Ledger nothing is billed.
 */
final class LateCharges
{
    /** Invoice statuses that no line may be added to. */
    public const SETTLED = ['paid', 'void', 'cancelled', 'refunded'];

    public function __construct(private readonly ?InvoiceGateway $gateway)
    {
    }

    /**
     * @return string|null the uuid of the invoice carrying the charge, null when none does
     */
    public function bill(string $company, string $order, string $description, int $amount): ?string
    {
        $latest = $this->gateway?->latest($company, $order);
        if ($this->gateway === null || $latest === null) {
            return null;
        }
        // A batch order whose draft was voided has no invoice of its own: the batch bills the charge.
        if (!$this->gateway->invoiced($company, $order) && BatchGuard::batched($company, null, $order)) {
            return null;
        }
        if (in_array($latest['status'], self::SETTLED, true)) {
            return $this->gateway->openNew($company, $order, $description, $amount, $latest['currency']);
        }
        $this->gateway->addLine($latest['uuid'], $description, $amount);

        return $latest['uuid'];
    }
}

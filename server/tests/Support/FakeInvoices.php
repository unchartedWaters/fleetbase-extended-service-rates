<?php

namespace Fleetbase\ExtendedServiceRates\Tests\Support;

use Fleetbase\ExtendedServiceRates\Invoices\InvoiceGateway;

/**
 * An invoicing system that has the one invoice it is given (or none), and records what it is asked.
 */
final class FakeInvoices implements InvoiceGateway
{
    /** @var list<array<int, mixed>> */
    public array $calls = [];

    /**
     * @param array{uuid: string, status: string, currency: string}|null $latest
     */
    public bool $broken = false;

    public function __construct(private readonly ?array $latest = null)
    {
    }

    public function latest(string $company, string $order): ?array
    {
        return $this->latest;
    }

    public function addLine(string $invoice, string $description, int $amount): void
    {
        $this->calls[] = ['addLine', $invoice, $description, $amount];
    }

    public function openNew(string $company, string $order, string $description, int $amount, string $currency): string
    {
        $this->calls[] = ['openNew', $order, $description, $amount, $currency];

        return 'new-invoice';
    }

    public function openBatch(string $company, string $customer, string $customerType, string $currency, string $notes, array $lines): string
    {
        if ($this->broken) {
            throw new \RuntimeException('Ledger is down.');
        }
        $this->calls[] = ['openBatch', $customer, $currency, $notes, $lines];

        return 'batch-invoice';
    }

    /** @var array<string, string|null> an invoice's status by uuid, null when deleted */
    public array $statuses = ['batch-invoice' => 'draft'];

    /** @var list<string> orders that have a live invoice of their own */
    public array $invoiced = [];

    public function voidDrafts(string $company, string $order): void
    {
        if ($this->broken) {
            throw new \RuntimeException('Ledger is down.');
        }
        $this->calls[] = ['voidDrafts', $order];
    }

    public function status(string $company, string $invoice): ?string
    {
        return $this->statuses[$invoice] ?? null;
    }

    public function invoiced(string $company, string $order): bool
    {
        return in_array($order, $this->invoiced, true);
    }
}

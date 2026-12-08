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
    public function __construct(private readonly ?array $latest)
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
}

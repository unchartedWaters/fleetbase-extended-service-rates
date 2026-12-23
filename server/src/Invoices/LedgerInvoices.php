<?php

declare(strict_types=1);

namespace Fleetbase\ExtendedServiceRates\Invoices;

use Illuminate\Container\Container;

/**
 * Ledger's invoices, for LateCharges. Ledger is optional, so its classes are named by string, as
 * Registration does, and every call goes through call(), which needs no Ledger class to exist. Not
 * covered by the unit tests, which have no Ledger; the compat smoke check and a live run are what
 * exercise it.
 */
final class LedgerInvoices implements InvoiceGateway
{
    private const INVOICE = 'Fleetbase\\Ledger\\Models\\Invoice';

    private const ITEM = 'Fleetbase\\Ledger\\Models\\InvoiceItem';

    private const SERVICE = 'Fleetbase\\Ledger\\Services\\InvoiceService';

    /** The gateway, or null when Ledger is not installed. */
    public static function make(): ?self
    {
        return class_exists(self::INVOICE) && class_exists(self::ITEM) && class_exists(self::SERVICE) ? new self() : null;
    }

    public function latest(string $company, string $order): ?array
    {
        $invoice = $this->newest($company, $order);
        if ($invoice === null) {
            return null;
        }

        return [
            'uuid'     => self::text(self::call($invoice, 'getAttribute', 'uuid')),
            'status'   => self::text(self::call($invoice, 'getAttribute', 'status')),
            'currency' => self::text(self::call($invoice, 'getAttribute', 'currency')),
        ];
    }

    public function addLine(string $invoice, string $description, int $amount): void
    {
        $query = self::call(self::instance(self::INVOICE), 'newQuery');
        $found = self::call(self::call($query, 'where', 'uuid', $invoice), 'firstOrFail');
        if (is_object($found) === false) {
            return;
        }
        $this->line($found, $description, $amount);
        $this->settle($found);
    }

    public function openNew(string $company, string $order, string $description, int $amount, string $currency): string
    {
        $latest = $this->newest($company, $order);
        $new    = self::call(self::call(self::instance(self::INVOICE), 'newQuery'), 'create', [
            'company_uuid'  => $company,
            'customer_uuid' => $latest === null ? null : self::call($latest, 'getAttribute', 'customer_uuid'),
            'customer_type' => $latest === null ? null : self::call($latest, 'getAttribute', 'customer_type'),
            'order_uuid'    => $order,
            'date'          => new \DateTimeImmutable(),
            'due_date'      => $latest === null ? null : self::call($latest, 'getAttribute', 'due_date'),
            'currency'      => $currency,
            'status'        => 'draft',
            'notes'         => 'Charge added after the order was invoiced',
        ]);
        if (is_object($new) === false) {
            throw new \UnexpectedValueException('Ledger made no invoice.');
        }
        $this->line($new, $description, $amount);
        $this->settle($new);
        self::call(Container::getInstance()->make(self::SERVICE), 'autoSendOnCreation', $new);

        return self::text(self::call($new, 'getAttribute', 'uuid'));
    }

    public function openBatch(string $company, string $customer, string $customerType, string $currency, string $notes, array $lines): string
    {
        $new = self::call(self::call(self::instance(self::INVOICE), 'newQuery'), 'create', [
            'company_uuid'  => $company,
            'customer_uuid' => $customer,
            'customer_type' => $customerType,
            'date'          => new \DateTimeImmutable(),
            'currency'      => $currency,
            'status'        => 'draft',
            'notes'         => $notes,
        ]);
        if (is_object($new) === false) {
            throw new \UnexpectedValueException('Ledger made no invoice.');
        }
        foreach ($lines as $line) {
            // The billing code travels in meta, for the accounting provider to pick its item from.
            $this->line($new, $line['name'], $line['unit_amount'], $line['quantity'], ['billing_code' => $line['billing_code']]);
        }
        $this->settle($new);

        return self::text(self::call($new, 'getAttribute', 'uuid'));
    }

    public function voidDrafts(string $company, string $order): void
    {
        $query = self::call(self::instance(self::INVOICE), 'newQuery');
        $query = self::call(self::call($query, 'where', 'company_uuid', $company), 'where', 'order_uuid', $order);
        $found = self::call(self::call($query, 'where', 'status', 'draft'), 'get');
        foreach (is_iterable($found) ? $found : [] as $invoice) {
            self::call(Container::getInstance()->make(self::SERVICE), 'void', $invoice, 'Billed with the customer\'s period invoice');
        }
    }

    public function status(string $company, string $invoice): ?string
    {
        $query = self::call(self::instance(self::INVOICE), 'newQuery');
        $query = self::call(self::call($query, 'where', 'company_uuid', $company), 'where', 'uuid', $invoice);
        $found = self::call($query, 'first');

        return is_object($found) ? self::text(self::call($found, 'getAttribute', 'status')) : null;
    }

    public function invoiced(string $company, string $order): bool
    {
        $query = self::call(self::instance(self::INVOICE), 'newQuery');
        $query = self::call(self::call($query, 'where', 'company_uuid', $company), 'where', 'order_uuid', $order);

        return (bool) self::call(self::call($query, 'whereNotIn', 'status', ['void', 'cancelled']), 'exists');
    }

    private function newest(string $company, string $order): ?object
    {
        $query = self::call(self::instance(self::INVOICE), 'newQuery');
        $query = self::call(self::call($query, 'where', 'company_uuid', $company), 'where', 'order_uuid', $order);
        $found = self::call(self::call($query, 'orderByDesc', 'created_at'), 'first');

        return is_object($found) ? $found : null;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function line(object $invoice, string $description, int $unit, int $quantity = 1, array $meta = []): void
    {
        $item = self::instance(self::ITEM, [
            'invoice_uuid' => self::call($invoice, 'getAttribute', 'uuid'),
            'description'  => mb_substr($description, 0, 191),
            'quantity'     => $quantity,
            'unit_price'   => $unit,
            'tax_rate'     => 0,
        ] + ($meta === [] ? [] : ['meta' => $meta]));
        self::call($item, 'calculateAmount');
        self::call($item, 'save');
    }

    private function settle(object $invoice): void
    {
        self::call($invoice, 'calculateTotals');
        self::call($invoice, 'save');
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function instance(string $class, array $attributes = []): object
    {
        return new $class($attributes);
    }

    private static function call(mixed $target, string $method, mixed ...$arguments): mixed
    {
        if (is_object($target) === false) {
            throw new \UnexpectedValueException("Ledger gave no object to call $method on.");
        }

        return $target->$method(...$arguments);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}

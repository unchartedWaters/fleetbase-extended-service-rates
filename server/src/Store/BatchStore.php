<?php

namespace Fleetbase\ExtendedServiceRates\Store;

use Fleetbase\ExtendedServiceRates\Billing\BatchInvoice;
use Fleetbase\ExtendedServiceRates\Billing\BillingPeriod;
use Fleetbase\ExtendedServiceRates\Invoices\InvoiceGateway;
use Fleetbase\ExtendedServiceRates\Models\Batch;
use Fleetbase\ExtendedServiceRates\Models\BatchShipment;
use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Models\ManualCharge;
use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Fleetbase\ExtendedServiceRates\Models\ProfileVersion;
use Fleetbase\ExtendedServiceRates\Orders\DistanceRefresh;
use Fleetbase\ExtendedServiceRates\Orders\PriceOrder;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Config;

/**
 * Bills a batch once: it records the period and its orders and makes the draft invoice in one
 * transaction, so a failure leaves nothing marked billed. The customer's row is locked first, so two
 * runs for one customer take turns. A batch whose invoice was voided or deleted no longer counts, and
 * is removed when its period or orders are billed again.
 */
final class BatchStore
{
    private readonly StoreContext $context;

    public function __construct(string $company, private readonly ?InvoiceGateway $invoices, private readonly ?PriceOrder $pricing = null)
    {
        $this->context = new StoreContext($company);
    }

    /**
     * The orders of these that no batch has billed yet.
     *
     * @param list<string> $orders
     *
     * @return list<string>
     */
    public function unbilled(array $orders): array
    {
        $billed = [];
        foreach ($this->holding($orders) as $shipment) {
            if ($this->live($shipment->batch_uuid)) {
                $billed[] = $shipment->order_uuid;
            }
        }

        return array_values(array_diff($orders, $billed));
    }

    /**
     * What the customer has waiting for this period: completed orders priced for batch billing, and
     * manual charges added to them since, both not yet billed. Give these to BatchInvoice::build.
     *
     * @return array{shipments: list<array{id: string, at: \DateTimeImmutable, currency: string, lines: list<array{billing_code: string, name: string, quantity: int, unit_amount: int, sources: list<string>}>}>, charges: list<array{id: string, at: \DateTimeImmutable, currency: string, lines: list<array{billing_code: string, name: string, quantity: int, unit_amount: int, sources: list<string>}>}>}
     */
    public function collect(string $customer, BillingPeriod $period): array
    {
        $company = $this->context->company;
        $orders  = [];
        $table   = Config::get('extended-service-rates.orders_table', 'orders');
        $found   = $this->context->connection()->table(is_string($table) ? $table : 'orders')
            ->where('company_uuid', $company)->where('customer_uuid', $customer)
            ->whereNull('deleted_at')->orderBy('uuid')->get(['uuid', 'status', 'order_config_uuid', 'scheduled_at', 'created_at']);
        $completed = $this->completedStatuses();
        foreach ($found as $order) {
            $at = $this->localTime($order->scheduled_at ?? $order->created_at);
            if ($at < $period->end && in_array($order->status, ['completed', $completed[self::text($order->order_config_uuid)] ?? 'completed'], true)) {
                $orders[self::text($order->uuid)] = $at;
            }
        }
        $this->priceUnpriced($customer, $orders, $period);
        $query = OrderRating::ofCompany($company)->where('status', OrderRating::PRICED);
        $query->getQuery()->whereIn('order_uuid', array_keys($orders))->whereNotNull('batch_lines')->orderBy('order_uuid');
        $ratings = [];
        foreach (OrderRating::listOf($query) as $rating) {
            $ratings[$rating->order_uuid] = $rating;
        }

        $query = ManualCharge::ofCompany($company);
        $query->getQuery()->whereIn('order_uuid', array_keys($ratings))->orderBy('added_at')->orderBy('uuid');
        $charges = ManualCharge::listOf($query);

        $shipments = [];
        foreach ($this->unbilled(array_keys($ratings)) as $order) {
            // Invoiced on its own since it was priced (its quote was bought by hand): not billed twice.
            if ($this->invoices?->invoiced($company, $order) === true) {
                continue;
            }
            $rating      = $ratings[$order];
            $shipments[] = [
                'id'       => $order,
                'at'       => $orders[$order],
                'currency' => (string) $rating->currency,
                'lines'    => self::withoutRemoved($rating, $charges),
            ];
        }

        $late = [];
        foreach ($charges as $charge) {
            $rating = $ratings[$charge->order_uuid];
            if ($charge->removed_at !== null || in_array($charge->uuid, $rating->priced_charges ?? [], true) || !$this->free($charge)) {
                continue;
            }
            $late[] = [
                'id'       => $charge->uuid,
                'at'       => max($this->localTime($charge->added_at), $orders[$charge->order_uuid]),
                'currency' => (string) $rating->currency,
                'lines'    => [[
                    'billing_code' => $this->billingCode($charge),
                    'name'         => $charge->line_name,
                    'quantity'     => 1,
                    'unit_amount'  => $charge->amount,
                    'sources'      => ['manual_charge:' . $charge->charge_key],
                ]],
            ];
        }

        return ['shipments' => $shipments, 'charges' => $late];
    }

    /**
     * Prices a batch customer's orders that have no price yet: the customer API fires no OrderReady,
     * and a failed pricing gets another try. Goes back to the customer's first batch, or this period
     * before there is one, so orders from before they were billed by the period stay as they are.
     *
     * @param array<string, \DateTimeImmutable> $orders completed orders, by when they happened
     */
    private function priceUnpriced(string $customer, array $orders, BillingPeriod $period): void
    {
        $company  = $this->context->company;
        $schedule = Customer::ofCompany($company)->where('customer_uuid', $customer);
        $schedule->getQuery()->whereNotNull('billing_schedule');
        if (!$schedule->exists()) {
            return;
        }
        $batches = Batch::ofCompany($company)->where('customer_uuid', $customer);
        $batches->getQuery()->orderBy('period_start');
        $first = Batch::firstOf($batches)?->period_start;
        $from  = $first === null ? $period->start : min($period->start, $this->localTime($first));
        $due   = array_keys(array_filter($orders, static fn (\DateTimeImmutable $at): bool => $at >= $from));
        $rated = OrderRating::ofCompany($company)->where('status', OrderRating::PRICED);
        $rated->getQuery()->whereIn('order_uuid', $due);
        foreach (array_diff($due, array_map(static fn (OrderRating $rating): string => $rating->order_uuid, OrderRating::listOf($rated))) as $order) {
            (new DistanceRefresh())->fillMissing($company, $order);
            ($this->pricing ?? Container::getInstance()->make(PriceOrder::class))->handle($company, $order);
        }
    }

    /**
     * @return string|null the draft invoice's uuid, or null when there is nothing to bill
     *
     * @throws StoreRefused
     */
    public function bill(string $customer, string $customerType, BatchInvoice $invoice): ?string
    {
        if ($invoice->lines === []) {
            return null;
        }
        if ($this->invoices === null) {
            throw StoreRefused::refuse('batch-no-ledger');
        }
        if (min(array_column($invoice->lines, 'amount')) < 0) {
            // Ledger's money cast keeps only digits, so a credit would be billed as a charge.
            throw StoreRefused::refuse('batch-negative-line');
        }
        $invoices = $this->invoices;
        $company  = $this->context->company;
        $start    = $invoice->period->start->format('Y-m-d');
        $end      = $invoice->period->end->format('Y-m-d');

        return $this->context->transaction(function () use ($invoices, $company, $customer, $customerType, $invoice, $start, $end): string {
            $this->lockCustomer($customer);
            $overlapping = Batch::ofCompany($company)->where('customer_uuid', $customer);
            $overlapping->getQuery()->where('period_start', '<', $end)->where('period_end', '>', $start);
            $conflicts = array_map(static fn (Batch $batch): string => $batch->uuid, Batch::listOf($overlapping));
            foreach ($conflicts as $batch) {
                if ($this->live($batch)) {
                    throw StoreRefused::refuse('batch-period-billed', ['start' => $start]);
                }
            }
            foreach ($this->holding($invoice->shipments) as $shipment) {
                $conflicts[] = $shipment->batch_uuid;
            }
            foreach ($invoice->charges as $charge) {
                $billed = $this->charge($charge, $customer)->invoice_uuid;
                if ($billed !== null) {
                    $found = Batch::firstOf(Batch::ofCompany($company)->where('invoice_uuid', $billed));
                    if ($found === null || $this->live($found->uuid)) {
                        throw StoreRefused::refuse('batch-charge-billed');
                    }
                    $conflicts[] = $found->uuid;
                }
            }
            foreach (array_unique($conflicts) as $batch) {
                if (!$this->live($batch)) {
                    $this->release($batch);
                }
            }
            foreach ($invoice->shipments as $order) {
                $this->check($order, $customer);
            }

            $batch = Batch::createWith([
                'company_uuid'  => $company,
                'customer_uuid' => $customer,
                'period_start'  => $start,
                'period_end'    => $end,
                'currency'      => $invoice->currency,
                'total'         => $invoice->total,
                'lines'         => $invoice->lines,
            ]);
            foreach ($invoice->shipments as $order) {
                BatchShipment::createWith(['company_uuid' => $company, 'batch_uuid' => $batch->uuid, 'order_uuid' => $order]);
            }

            $last  = $invoice->period->end->modify('-1 day')->format('Y-m-d');
            $uuid  = $invoices->openBatch($company, $customer, $customerType, (string) $invoice->currency, "Services from $start to $last", $invoice->lines);
            $batch->fill(['invoice_uuid' => $uuid])->save();
            foreach ($this->pricedCharges($invoice->shipments) as $charge) {
                // Billed inside the order's price, so it can't be removed any more.
                ManualCharge::ofCompany($company)->whereKey($charge)->whereNull('invoice_uuid')->whereNull('removed_at')
                    ->update(['invoice_uuid' => $uuid]);
            }
            foreach ($invoice->charges as $charge) {
                // A charge never changes once saved, except for removal and this claim.
                $claimed = ManualCharge::ofCompany($company)->whereKey($charge)->whereNull('invoice_uuid')->whereNull('removed_at')
                    ->update(['invoice_uuid' => $uuid]);
                if ($claimed !== 1) {
                    throw StoreRefused::refuse('batch-charge-billed');
                }
            }

            return $uuid;
        });
    }

    private function check(string $order, string $customer): void
    {
        $row = $this->context->order($order);
        if ($row === null || ($row->customer_uuid ?? null) !== $customer) {
            throw StoreRefused::refuse('batch-not-customers-order', ['order' => $order]);
        }
        if ($this->holding([$order]) !== []) {
            throw StoreRefused::refuse('batch-order-billed', ['order' => $order]);
        }
        if ($this->invoices?->invoiced($this->context->company, $order) === true) {
            throw StoreRefused::refuse('batch-order-invoiced', ['order' => $order]);
        }
    }

    /** The charge, when it is on one of this customer's orders and not removed. */
    private function charge(string $uuid, string $customer): ManualCharge
    {
        $charge = ManualCharge::firstOf(ManualCharge::ofCompany($this->context->company)->whereKey($uuid));
        if ($charge === null || $charge->removed_at !== null || $this->customerOf($charge->order_uuid) !== $customer) {
            throw StoreRefused::refuse('batch-charge-billed');
        }

        return $charge;
    }

    /**
     * Forgets the batch behind this invoice, if the invoice was voided or deleted, so its charges can
     * be corrected.
     */
    public function releaseVoided(string $invoice): void
    {
        $batch = Batch::firstOf(Batch::ofCompany($this->context->company)->where('invoice_uuid', $invoice));
        if ($batch !== null && !$this->live($batch->uuid)) {
            $this->context->transaction(fn () => $this->release($batch->uuid));
        }
    }

    /**
     * @param list<string> $orders
     *
     * @return list<string> the manual charges priced into these orders
     */
    private function pricedCharges(array $orders): array
    {
        $query = OrderRating::ofCompany($this->context->company);
        $query->getQuery()->whereIn('order_uuid', $orders);

        return array_merge([], ...array_map(static fn (OrderRating $rating): array => $rating->priced_charges ?? [], OrderRating::listOf($query)));
    }

    /**
     * The status each order config completes with, when it names its own.
     *
     * @return array<string, string>
     */
    private function completedStatuses(): array
    {
        $statuses = [];
        foreach ($this->context->connection()->table('order_configs')->where('company_uuid', $this->context->company)->get(['uuid', 'meta']) as $config) {
            $meta = json_decode(self::text($config->meta), true);
            $code = is_array($meta) && is_array($meta['lifecycle'] ?? null) ? ($meta['lifecycle']['completed'] ?? null) : null;
            if (is_string($code) && $code !== '') {
                $statuses[self::text($config->uuid)] = $code;
            }
        }

        return $statuses;
    }

    /** A stored time, read in the application's time zone, as manual charges are. */
    private function localTime(mixed $stored): \DateTimeImmutable
    {
        $zone = Config::get('app.timezone', 'UTC');

        return new \DateTimeImmutable(self::text($stored), new \DateTimeZone(is_string($zone) ? $zone : 'UTC'));
    }

    private function customerOf(string $order): mixed
    {
        $row = $this->context->order($order);

        return $row->customer_uuid ?? null;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** Not billed, or billed by a batch whose invoice was voided or deleted. */
    private function free(ManualCharge $charge): bool
    {
        if ($charge->invoice_uuid === null) {
            return true;
        }
        $batch = Batch::firstOf(Batch::ofCompany($this->context->company)->where('invoice_uuid', $charge->invoice_uuid));

        return $batch !== null && !$this->live($batch->uuid);
    }

    /** Forgets a batch whose invoice is gone, so its orders and charges wait again. */
    private function release(string $batch): void
    {
        $company = $this->context->company;
        $invoice = Batch::firstOf(Batch::ofCompany($company)->whereKey($batch))?->invoice_uuid;
        if ($invoice !== null) {
            ManualCharge::ofCompany($company)->where('invoice_uuid', $invoice)->update(['invoice_uuid' => null]);
        }
        Batch::ofCompany($company)->whereKey($batch)->delete();
    }

    /**
     * The order's price without the charges that were priced into it and removed since. A percentage
     * fee worked out on top of one stays as priced.
     *
     * @param list<ManualCharge> $charges
     *
     * @return list<array{billing_code: string, name: string, quantity: int, unit_amount: int, sources: list<string>}>
     */
    private static function withoutRemoved(OrderRating $rating, array $charges): array
    {
        $lines = $rating->batch_lines ?? [];
        foreach ($charges as $charge) {
            if ($charge->order_uuid !== $rating->order_uuid || $charge->removed_at === null || !in_array($charge->uuid, $rating->priced_charges ?? [], true)) {
                continue;
            }
            foreach ($lines as $position => $line) {
                if ($line['unit_amount'] === $charge->amount && $line['quantity'] > 0 && in_array('manual_charge:' . $charge->charge_key, $line['sources'], true)) {
                    $lines[$position]['quantity']--;
                    break;
                }
            }
        }

        return array_values(array_filter($lines, static fn (array $line): bool => $line['quantity'] > 0));
    }

    /** The code a charge bills under: its definition's own, else its product's. */
    private function billingCode(ManualCharge $charge): string
    {
        $version = ProfileVersion::firstOf(ProfileVersion::ofCompany($this->context->company)->whereKey($charge->profile_version_uuid));
        $known   = $version?->definition['manual_charges'] ?? [];
        foreach (is_array($known) ? $known : [] as $definition) {
            if (is_array($definition) && ($definition['key'] ?? null) === $charge->charge_key && is_string($definition['code'] ?? null)) {
                return $definition['code'];
            }
        }

        return $charge->product;
    }

    /**
     * Makes other runs for this customer wait until this one ends.
     *
     * @throws StoreRefused
     */
    private function lockCustomer(string $customer): void
    {
        $found = $this->context->connection()->table('contacts')
            ->where('uuid', $customer)->where('company_uuid', $this->context->company)->where('type', 'customer')
            ->whereNull('deleted_at')->lockForUpdate()->first(['uuid']);
        if ($found === null) {
            throw StoreRefused::refuse('not-a-customer');
        }
    }

    /**
     * @param list<string> $orders
     *
     * @return list<BatchShipment>
     */
    private function holding(array $orders): array
    {
        $query = BatchShipment::ofCompany($this->context->company);
        $query->getQuery()->whereIn('order_uuid', $orders);

        return BatchShipment::listOf($query);
    }

    /** Whether the batch still bills: its invoice exists and isn't void. */
    private function live(string $batch): bool
    {
        $found   = Batch::firstOf(Batch::ofCompany($this->context->company)->whereKey($batch));
        $invoice = $found?->invoice_uuid;
        $status  = $invoice === null ? null : $this->invoices?->status($this->context->company, $invoice);

        // Without Ledger nothing is known about the invoice, so the batch stands.
        return $this->invoices === null || ($status !== null && !in_array($status, ['void', 'cancelled'], true));
    }
}

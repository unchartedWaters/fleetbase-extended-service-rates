<?php

namespace Fleetbase\ExtendedServiceRates\Store;

use Fleetbase\ExtendedServiceRates\Billing\BatchInvoice;
use Fleetbase\ExtendedServiceRates\Invoices\InvoiceGateway;
use Fleetbase\ExtendedServiceRates\Models\Batch;
use Fleetbase\ExtendedServiceRates\Models\BatchShipment;

/**
 * Bills a batch once: it records the period and its orders and makes the draft invoice in one
 * transaction, so a failure leaves nothing marked billed. The customer's row is locked first, so two
 * runs for one customer take turns. A batch whose invoice was voided or deleted no longer counts, and
 * is removed when its period or orders are billed again.
 */
final class BatchStore
{
    private readonly StoreContext $context;

    public function __construct(string $company, private readonly ?InvoiceGateway $invoices)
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
            foreach (array_unique($conflicts) as $batch) {
                if (!$this->live($batch)) {
                    Batch::ofCompany($company)->whereKey($batch)->delete();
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

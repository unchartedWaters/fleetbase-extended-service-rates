<?php

namespace Fleetbase\ExtendedServiceRates\Orders;

use Fleetbase\ExtendedServiceRates\Invoices\InvoiceGateway;
use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Fleetbase\ExtendedServiceRates\Store\StoreContext;

/**
 * Prices a ready order once and attaches the price as a purchased ServiceQuote. The OrderRating
 * row is written last, inside the same transaction as the quote and its purchase, so a row with
 * status priced always has a bought quote. Never throws for a rating or Fleet-Ops problem.
 */
final class PriceOrder
{
    public const ERROR_KEY = 'extended-service-rates.order.rating-error';

    /** The quote is bought at once, which clears this; it only bounds a quote that is never bought. */
    private const HOLD = 'PT1H';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (callable(): \DateTimeImmutable)|null $clock now, for tests
     */
    public function __construct(
        private readonly OrderSource $orders,
        private readonly QuotePricer $pricer,
        private readonly QuoteSink $sink,
        ?callable $clock = null,
        private readonly ?InvoiceGateway $invoices = null,
    ) {
        $this->clock = $clock === null
            ? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now')
            : \Closure::fromCallable($clock);
    }

    public function handle(string $company, string $orderUuid): ?OrderRating
    {
        $subject = $this->orders->subject($company, $orderUuid);
        if ($subject === null) {
            return null;
        }
        $existing = $this->row($company, $orderUuid);
        if ($existing !== null && $this->done($company, $existing)) {
            return $existing;
        }

        try {
            if ($subject->alreadyPurchased && !$this->batchBilled($company, $orderUuid)) {
                return $this->purchased($company, $orderUuid);
            }
            $result = $this->pricer->price($subject);
            $status = $result['status'] ?? null;
            if ($status === 'priced') {
                return $this->priced($company, $orderUuid, $result);
            }
            if ($status === 'failed') {
                return $this->record($company, $orderUuid, OrderRating::FAILED, [
                    'problem_key'    => is_string($result['key'] ?? null) ? $result['key'] : self::ERROR_KEY,
                    'problem_params' => is_array($result['params'] ?? null) ? $result['params'] : null,
                ]);
            }
            if ($status === 'skipped') {
                return $this->record($company, $orderUuid, OrderRating::SKIPPED, [
                    'problem_key' => is_string($result['reason'] ?? null) ? $result['reason'] : 'unknown',
                ]);
            }
            throw new \UnexpectedValueException('The pricer gave an unknown status.');
        } catch (\Throwable $failure) {
            Failure::log($failure, $orderUuid);

            return $this->failed($company, $orderUuid, $failure instanceof AlreadyPurchased);
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private function priced(string $company, string $orderUuid, array $result): OrderRating
    {
        $quote     = is_array($result['quote'] ?? null) ? array_filter($result['quote'], 'is_string', ARRAY_FILTER_USE_KEY) : throw new \UnexpectedValueException('No quote.');
        $quoteMeta = is_array($quote['meta'] ?? null) ? $quote['meta'] : [];
        $meta      = [
            'profile' => $result['profile'] ?? null,
            'version' => $result['version'] ?? null,
            'inputs'  => $result['inputs'] ?? ($quoteMeta['inputs'] ?? null),
            'source'  => $result['source'] ?? null,
            // in the order of the quote's items: the invoice reads lines[i] for item i
            'lines'   => $quote['lines'] ?? [],
        ];
        $profile = is_string($result['profile'] ?? null) ? $result['profile'] : null;
        $version = is_int($result['version'] ?? null) ? $result['version'] : null;
        $source  = is_array($result['source'] ?? null) ? $result['source'] : null;

        if ($this->batchBilled($company, $orderUuid)) {
            // No quote is bought, so Ledger makes no invoice; BatchStore bills these lines later.
            $row = $this->record($company, $orderUuid, OrderRating::PRICED, [
                'batch_lines'     => $quote['lines'] ?? [],
                'currency'        => $quote['currency'] ?? null,
                'priced_charges'  => $result['charges'] ?? [],
                'profile_key'     => $profile,
                'profile_version' => $version,
                'source'          => $source,
            ]);
            // A quote bought at order creation left a draft invoice behind. Voided only now that the
            // lines are kept; if that fails, the order stays billed on its own and the batch skips it.
            try {
                $this->invoices?->voidDrafts($company, $orderUuid);
            } catch (\Throwable $failure) {
                Failure::log($failure, $orderUuid);
            }

            return $row;
        }

        /** @var OrderRating $row */
        $row = (new OrderRating())->getConnection()->transaction(function () use ($company, $orderUuid, $quote, $meta, $profile, $version, $source): OrderRating {
            $expires = ($this->clock)()->add(new \DateInterval(self::HOLD));
            $uuid    = $this->sink->create($company, $quote, $meta, $expires);
            $this->sink->purchase($company, $orderUuid, $uuid, ['extended_service_rates' => $meta]);

            return $this->record($company, $orderUuid, OrderRating::PRICED, [
                'quote_uuid'      => $uuid,
                'profile_key'     => $profile,
                'profile_version' => $version,
                'source'          => $source,
            ]);
        });

        return $row;
    }

    /**
     * After a rollback: a run that lost a race may find the winner's row, which must stand.
     */
    private function failed(string $company, string $orderUuid, bool $purchased = false): ?OrderRating
    {
        try {
            $winner = $this->row($company, $orderUuid);
            if ($winner !== null && $this->done($company, $winner)) {
                return $winner;
            }

            if ($purchased) {
                return $this->purchased($company, $orderUuid);
            }

            return $this->record($company, $orderUuid, OrderRating::FAILED, ['problem_key' => self::ERROR_KEY]);
        } catch (\Throwable $failure) {
            Failure::log($failure, $orderUuid);

            return null;
        }
    }

    private function done(string $company, OrderRating $row): bool
    {
        return $row->status === OrderRating::PRICED
            && ($row->batch_lines !== null || ($row->quote_uuid !== null && $this->sink->exists($company, $row->quote_uuid)));
    }

    private function batchBilled(string $company, string $orderUuid): bool
    {
        $order    = (new StoreContext($company))->order($orderUuid);
        $customer = $order->customer_uuid ?? null;

        // Money already taken at checkout stays outside the batch, which would ask for it again.
        return is_string($customer)
            && !$this->sink->paidAtCheckout($company, $orderUuid)
            && Customer::ofCompany($company)->where('customer_uuid', $customer)->whereNotNull('billing_schedule')->exists();
    }

    /**
     * An order that already has a purchase rate is not priced again. When the rate is an extended quote
     * the order form bought, the order is priced from that quote; any other rate is the user's choice.
     */
    private function purchased(string $company, string $orderUuid): OrderRating
    {
        $bought = $this->sink->adoptBoughtQuote($company, $orderUuid);
        if ($bought === null) {
            return $this->record($company, $orderUuid, OrderRating::SKIPPED, ['problem_key' => 'already-purchased']);
        }

        return $this->record($company, $orderUuid, OrderRating::PRICED, [
            'quote_uuid'      => $bought['uuid'],
            'profile_key'     => $bought['profile'],
            'profile_version' => $bought['version'],
            'source'          => $bought['source'],
        ]);
    }

    private function row(string $company, string $orderUuid): ?OrderRating
    {
        return OrderRating::firstOf(OrderRating::ofCompany($company)->where('order_uuid', $orderUuid));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function record(string $company, string $orderUuid, string $status, array $fields): OrderRating
    {
        $values = array_merge(
            ['quote_uuid' => null, 'batch_lines' => null, 'currency' => null, 'priced_charges' => null, 'problem_key' => null, 'problem_params' => null, 'source' => null, 'profile_key' => null, 'profile_version' => null],
            $fields,
            ['status' => $status],
        );
        $row = $this->row($company, $orderUuid) ?? new OrderRating(['company_uuid' => $company, 'order_uuid' => $orderUuid]);
        $row->fill($values)->save();

        return $row;
    }
}

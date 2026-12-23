<?php

namespace Fleetbase\ExtendedServiceRates\Admin;

use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Fleetbase\ExtendedServiceRates\Orders\DistanceRefresh;
use Fleetbase\ExtendedServiceRates\Orders\PriceOrder;
use Fleetbase\ExtendedServiceRates\Store\StoreContext;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Config;

/**
 * How an order was priced, as the console reads it, and a retry of an order that isn't priced.
 * An order is named by its uuid or its public id; another company's order is not found.
 */
final class OrderRatings
{
    private readonly StoreContext $context;

    public function __construct(private readonly string $company)
    {
        $this->context = new StoreContext($company);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $order): array
    {
        return $this->body($this->uuid($order));
    }

    /**
     * Prices the order now, in this request, then shows the result.
     *
     * @return array<string, mixed>
     */
    public function retry(string $order): array
    {
        $uuid = $this->uuid($order);
        if ($this->row($uuid)?->status === OrderRating::PRICED) {
            throw AdminRefused::invalid('order-already-priced');
        }
        // the listener refreshes the distance first (OrderReady carries only a preliminary one); so does a retry
        (new DistanceRefresh())->refresh($this->company, $uuid);
        Container::getInstance()->make(PriceOrder::class)->handle($this->company, $uuid);

        return $this->body($uuid);
    }

    private function uuid(string $order): string
    {
        $found = $this->context->order($order);
        if ($found === null) {
            $table = Config::get('extended-service-rates.orders_table', 'orders');
            $found = $this->context->connection()->table(is_string($table) ? $table : 'orders')
                ->where('public_id', $order)
                ->where('company_uuid', $this->company)
                ->whereNull('deleted_at')
                ->first(['uuid']);
        }
        $uuid = $found->uuid ?? null;

        return is_string($uuid) ? $uuid : throw AdminRefused::notFound();
    }

    private function row(string $uuid): ?OrderRating
    {
        return OrderRating::firstOf(OrderRating::ofCompany($this->company)->where('order_uuid', $uuid));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $uuid): array
    {
        $row     = $this->row($uuid);
        $problem = null;
        if ($row?->status === OrderRating::FAILED && $row->problem_key !== null) {
            $problem = ['key' => $row->problem_key, 'params' => $row->problem_params ?? []];
        } elseif ($row?->status === OrderRating::SKIPPED) {
            $problem = ['key' => 'extended-service-rates.order.skipped.' . $row->problem_key, 'params' => []];
        }

        return [
            'order_uuid' => $uuid,
            'status'     => $row === null ? 'none' : $row->status,
            'quote'      => $row === null ? null : $this->kept($row) ?? $this->quote($row->quote_uuid),
            'problem'    => $problem,
            'profile'    => $row === null || $row->profile_key === null ? null : ['key' => $row->profile_key, 'version' => $row->profile_version],
            'source'     => $row?->source,
        ];
    }

    /**
     * A batch customer's price, kept on the rating instead of a quote.
     *
     * @return array{uuid: string, amount: int, currency: string|null, lines: list<array{name: string, code: string|null, amount: int}>}|null
     */
    private function kept(OrderRating $row): ?array
    {
        if ($row->batch_lines === null) {
            return null;
        }
        $lines = array_map(static fn (array $line): array => [
            'name'   => $line['name'],
            'code'   => $line['billing_code'],
            'amount' => $line['amount'],
        ], $row->batch_lines);

        return ['uuid' => '', 'amount' => array_sum(array_column($lines, 'amount')), 'currency' => $row->currency, 'lines' => $lines];
    }

    /**
     * @return array{uuid: string, amount: int, currency: string|null, lines: list<array{name: string, code: string|null, amount: int}>}|null
     */
    private function quote(?string $uuid): ?array
    {
        if ($uuid === null) {
            return null;
        }
        $quote = $this->context->connection()->table('service_quotes')
            ->where('uuid', $uuid)
            ->where('company_uuid', $this->company)
            ->whereNull('deleted_at')
            ->first(['uuid', 'amount', 'currency']);
        if ($quote === null) {
            return null;
        }

        $lines = [];
        $items = $this->context->connection()->table('service_quote_items')
            ->where('service_quote_uuid', $uuid)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['details', 'code', 'amount']);
        foreach ($items as $item) {
            $lines[] = [
                'name'   => is_string($item->details) ? $item->details : '',
                'code'   => is_string($item->code) ? $item->code : null,
                'amount' => is_numeric($item->amount) ? (int) $item->amount : 0,
            ];
        }

        return [
            'uuid'     => $uuid,
            'amount'   => is_numeric($quote->amount) ? (int) $quote->amount : 0,
            'currency' => is_string($quote->currency) ? $quote->currency : null,
            'lines'    => $lines,
        ];
    }
}

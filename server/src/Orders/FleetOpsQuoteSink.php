<?php

namespace Fleetbase\ExtendedServiceRates\Orders;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Writes the quote with Fleet-Ops' own models, named as strings so there is no composer dependency.
 * Model classes are constructor-injected for tests.
 */
final class FleetOpsQuoteSink implements QuoteSink
{
    public const SERVICE = 'Extended Service Rates';

    public function __construct(
        private readonly string $quoteClass = 'Fleetbase\\FleetOps\\Models\\ServiceQuote',
        private readonly string $itemClass = 'Fleetbase\\FleetOps\\Models\\ServiceQuoteItem',
        private readonly string $orderClass = 'Fleetbase\\FleetOps\\Models\\Order',
    ) {
    }

    public function create(string $company, array $quote, array $meta, ?\DateTimeImmutable $expiresAt): string
    {
        $quoteClass = $this->model($this->quoteClass);
        $itemClass  = $this->model($this->itemClass);
        $currency   = is_string($quote['currency'] ?? null) ? $quote['currency'] : throw new \UnexpectedValueException('No currency.');
        $total      = is_int($quote['total'] ?? null) ? $quote['total'] : throw new \UnexpectedValueException('No total.');
        $lines      = is_array($quote['lines'] ?? null) ? array_values($quote['lines']) : [];

        $items = [];
        $sum   = 0;
        foreach ($lines as $line) {
            if (!is_array($line) || !is_int($line['quantity'] ?? null) || !is_int($line['unit_amount'] ?? null)) {
                throw new \UnexpectedValueException('A quote line has no integer quantity and unit amount.');
            }
            $amount  = $line['quantity'] * $line['unit_amount'];
            $sum += $amount;
            $items[] = [
                'details'  => is_string($line['name'] ?? null) ? $line['name'] : '',
                'code'     => is_string($line['billing_code'] ?? null) ? $line['billing_code'] : null,
                'amount'   => $amount,
                'currency' => $currency,
            ];
        }
        if ($sum !== $total) {
            throw new \UnexpectedValueException("The items add up to $sum, not the quote's $total.");
        }

        $created = $quoteClass::query()->create([
            'company_uuid'      => $company,
            'service_rate_uuid' => null,
            'amount'            => $total,
            'currency'          => $currency,
            'request_id'        => 'esr_' . Str::random(16),
            'expired_at'        => $expiresAt?->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
            'meta'              => ['extended_service_rates' => $meta],
        ]);
        $uuid = $created->getAttribute('uuid');
        if (!is_string($uuid)) {
            throw new \RuntimeException('The quote has no uuid.');
        }
        foreach ($items as $item) {
            $itemClass::query()->create($item + ['service_quote_uuid' => $uuid]);
        }

        return $uuid;
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function purchase(string $company, string $orderUuid, string $quoteUuid, array $meta): void
    {
        $quoteClass = $this->model($this->quoteClass);
        $orderClass = $this->model($this->orderClass);

        $quote = $quoteClass::query()->withoutGlobalScopes()
            ->where('uuid', $quoteUuid)->where('company_uuid', $company)->first();
        // Locked inside PriceOrder's transaction, so a concurrent run waits and then sees the purchase
        $locked = $orderClass::query();
        $locked->lockForUpdate();
        $order = $locked->where('uuid', $orderUuid)->where('company_uuid', $company)->first();
        if ($quote === null || $order === null) {
            throw new \RuntimeException('The quote or the order is not the company\'s.');
        }
        $bought = $order->getAttribute('purchase_rate_uuid');
        if (is_string($bought) && $bought !== '') {
            throw new AlreadyPurchased('The order already has a purchase rate.');
        }
        // Fleet-Ops' own purchase: PurchaseRate, its transaction and the order's purchase_rate_uuid
        if (!method_exists($order, 'purchaseServiceQuote') || $order->purchaseServiceQuote($quote, $meta) === false) {
            throw new \RuntimeException('Fleet-Ops did not buy the quote.');
        }
        // A bought quote must outlive the ExpiryScope, which hides it once expired_at has passed
        $quoteClass::query()->withoutGlobalScopes()->where('uuid', $quoteUuid)->update(['expired_at' => null]);
    }

    public function adoptBoughtQuote(string $company, string $orderUuid): ?array
    {
        $connection = $this->model($this->orderClass)::query()->getConnection();
        $rate       = $connection->table('orders')->where('uuid', $orderUuid)->where('company_uuid', $company)->value('purchase_rate_uuid');
        $quote      = is_string($rate) && $rate !== '' ? $connection->table('purchase_rates')->where('uuid', $rate)->where('company_uuid', $company)->value('service_quote_uuid') : null;
        $meta       = is_string($quote) ? $connection->table('service_quotes')->where('uuid', $quote)->where('company_uuid', $company)->value('meta') : null;
        $ours       = is_string($meta) ? json_decode($meta, true) : null;
        $ours       = is_array($ours) && is_array($ours['extended_service_rates'] ?? null) ? $ours['extended_service_rates'] : null;
        if (!is_string($quote) || $ours === null) {
            return null;
        }
        // Fleet-Ops bought it, not purchase(): keep the quote past the ExpiryScope as purchase() does
        $connection->table('service_quotes')->where('uuid', $quote)->update(['expired_at' => null]);

        return [
            'uuid'    => $quote,
            'profile' => is_string($ours['profile'] ?? null) ? $ours['profile'] : null,
            'version' => is_int($ours['version'] ?? null) ? $ours['version'] : null,
            'source'  => is_array($ours['source'] ?? null) ? array_filter($ours['source'], 'is_string', ARRAY_FILTER_USE_KEY) : null,
        ];
    }

    public function paidAtCheckout(string $company, string $orderUuid): bool
    {
        $connection = $this->model($this->orderClass)::query()->getConnection();
        $rate       = $connection->table('orders')->where('uuid', $orderUuid)->where('company_uuid', $company)->value('purchase_rate_uuid');
        $quote      = is_string($rate) && $rate !== '' ? $connection->table('purchase_rates')->where('uuid', $rate)->where('company_uuid', $company)->value('service_quote_uuid') : null;

        // The paid rate is another one than the order's: Fleet-Ops buys the quote again for the order
        return is_string($quote) && $connection->table('purchase_rates')->where('company_uuid', $company)->where('service_quote_uuid', $quote)->whereNotNull('meta->stripe_checkout_session_id')->exists();
    }

    public function exists(string $company, string $quoteUuid): bool
    {
        return $this->model($this->quoteClass)::query()->withoutGlobalScopes()
            ->where('uuid', $quoteUuid)->where('company_uuid', $company)->whereNull('deleted_at')->exists();
    }

    public function render(string $company, string $quoteUuid): array
    {
        $quoteClass = $this->model($this->quoteClass);
        $itemClass  = $this->model($this->itemClass);
        $quote      = $quoteClass::query()->withoutGlobalScopes()
            ->where('uuid', $quoteUuid)->where('company_uuid', $company)->where('deleted_at', null)->first();
        if (!$quote instanceof Model) {
            throw new \RuntimeException('No such quote.');
        }
        $items = [];
        foreach ($itemClass::query()->withoutGlobalScopes()
            ->where('service_quote_uuid', $quoteUuid)->where('deleted_at', null)->get()->sortBy('id') as $item) {
            $items[] = [
                'details' => $item->getAttribute('details'),
                'amount'  => self::int($item->getAttribute('amount')),
                'code'    => $item->getAttribute('code'),
            ];
        }

        return [
            'uuid'              => $quote->getAttribute('uuid'),
            'public_id'         => $quote->getAttribute('public_id'),
            'request_id'        => $quote->getAttribute('request_id'),
            'amount'            => self::int($quote->getAttribute('amount')),
            'currency'          => $quote->getAttribute('currency'),
            'service_rate_name' => self::SERVICE,
            'service_name'      => self::SERVICE,
            'items'             => $items,
            'meta'              => $quote->getAttribute('meta'),
        ];
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @return class-string<Model>
     */
    private function model(string $class): string
    {
        if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
            throw new \RuntimeException("$class is not available.");
        }

        return $class;
    }
}

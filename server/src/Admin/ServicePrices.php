<?php

namespace Fleetbase\ExtendedServiceRates\Admin;

use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;

/**
 * What each service adds to the order being filled in: the order priced with the service ticked
 * and again with it unticked, by the same pricer that prices the order. A service that adds
 * nothing, or an order that can't be priced either way, has no price to show.
 */
final class ServicePrices
{
    /** Each service costs two pricings, so a profile with more services than this shows no price for the rest. */
    public const MAX = 10;

    public function __construct(private readonly QuotePricer $pricer)
    {
    }

    /**
     * @param list<string> $keys the service attributes
     *
     * @return array<string, array{amount: int, currency: string}|null>
     */
    public function for(RatingSubject $subject, array $keys): array
    {
        $prices = [];
        foreach ($keys as $position => $key) {
            $prices[$key] = $position < self::MAX ? $this->price($subject, $key) : null;
        }

        return $prices;
    }

    /**
     * @return array{amount: int, currency: string}|null
     */
    private function price(RatingSubject $subject, string $key): ?array
    {
        $with    = $this->total($subject, $key, true);
        $without = $this->total($subject, $key, false);
        if ($with === null || $without === null || $with[0] <= $without[0]) {
            return null;
        }

        return ['amount' => $with[0] - $without[0], 'currency' => $with[1]];
    }

    /**
     * @return array{int, string}|null the order's total and currency with the service on or off
     */
    private function total(RatingSubject $subject, string $key, bool $on): ?array
    {
        $inputs               = $subject->inputs;
        $attributes           = is_array($inputs['attributes'] ?? null) ? $inputs['attributes'] : [];
        $attributes[$key]     = $on;
        $inputs['attributes'] = $attributes;
        $result               = $this->pricer->price(new RatingSubject(
            $subject->company,
            $subject->orderUuid,
            $subject->customerUuid,
            $subject->customerIsContact,
            $subject->scheduledAt,
            $subject->createdAt,
            $subject->distanceMeters,
            $subject->entities,
            $inputs,
            $subject->alreadyPurchased,
        ));
        $quote = $result['quote'] ?? null;
        if (($result['status'] ?? null) !== 'priced' || is_array($quote) === false) {
            return null;
        }
        $total    = $quote['total'] ?? null;
        $currency = $quote['currency'] ?? null;

        return is_int($total) && is_string($currency) ? [$total, $currency] : null;
    }
}

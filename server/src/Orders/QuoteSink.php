<?php

namespace Fleetbase\ExtendedServiceRates\Orders;

/**
 * Writes a priced quote into Fleet-Ops as an ordinary ServiceQuote with items (service_rate_uuid
 * null) and buys it for an order. The real implementation names Fleet-Ops classes as guarded
 * strings; tests use a fake.
 */
interface QuoteSink
{
    /**
     * @param array<string, mixed> $quote RatingEngine quote array (currency, total, lines)
     * @param array<string, mixed> $meta  stored as ServiceQuote.meta.extended_service_rates
     *
     * @return string the new quote's uuid
     */
    public function create(string $company, array $quote, array $meta, ?\DateTimeImmutable $expiresAt): string;

    /**
     * Buys the quote for the order (Order::purchaseServiceQuote) and clears the quote's expiry.
     *
     * @param array<string, mixed> $meta
     */
    public function purchase(string $company, string $orderUuid, string $quoteUuid, array $meta): void;

    /**
     * The extended quote the order bought on its own (in the order form), or null when it bought
     * nothing or a built-in quote (and clears the quote's expiry, as purchase() does): its uuid and the profile, version and source it was priced from.
     *
     * @return array{uuid: string, profile: string|null, version: int|null, source: array<string, mixed>|null}|null
     */
    public function adoptBoughtQuote(string $company, string $orderUuid): ?array;

    /** True when the quote exists and belongs to the company. */
    public function exists(string $company, string $quoteUuid): bool;

    /**
     * The quote as the order form lists it (the keys Fleet-Ops' own quote resource gives, plus a
     * service_rate_name and service_name of "Extended Service Rates"): uuid, public_id, request_id,
     * amount, currency, service_rate_name, service_name, items [details, amount, code], meta.
     *
     * @return array<string, mixed>
     */
    public function render(string $company, string $quoteUuid): array;

    /**
     * Whether the order's quote was already paid for through Fleet-Ops' Stripe checkout.
     */
    public function paidAtCheckout(string $company, string $orderUuid): bool;
}

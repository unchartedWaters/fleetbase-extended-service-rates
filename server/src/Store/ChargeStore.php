<?php

namespace Fleetbase\ExtendedServiceRates\Store;

use Fleetbase\ExtendedServiceRates\Models\ManualCharge;
use Fleetbase\ExtendedServiceRates\Models\ProfileVersion;

/**
 * Manual charges, for RatingStore: only on the company's own orders, at most 20 not removed on
 * one order, and removed once. The caller works out the charge's amount and holds the profile
 * lock while it adds (Admin\Charges does both), so two charges added at once can't pass the limit.
 */
final class ChargeStore
{
    public const MAX_PER_ORDER = 20;

    private const FIELDS = ['charge_key', 'product', 'quantity', 'amount', 'line_name', 'note', 'invoice_uuid'];

    public function __construct(private readonly StoreContext $context)
    {
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws StoreRefused
     */
    public function add(string $orderUuid, ProfileVersion $version, array $fields, ?string $userUuid): ManualCharge
    {
        $this->context->own($version);
        if ($this->context->order($orderUuid) === null) {
            throw StoreRefused::refuse('order-not-found', [], 'order_uuid');
        }
        $count = ManualCharge::ofCompany($this->context->company)
            ->where('order_uuid', $orderUuid)->whereNull('removed_at')->count();
        if ($count >= self::MAX_PER_ORDER) {
            throw StoreRefused::refuse('too-many-charges', ['max' => self::MAX_PER_ORDER]);
        }

        return ManualCharge::createWith(array_intersect_key($fields, array_flip(self::FIELDS)) + [
            'company_uuid'         => $this->context->company,
            'order_uuid'           => $orderUuid,
            'profile_version_uuid' => $version->uuid,
            'added_by_uuid'        => $userUuid,
            'added_at'             => $this->context->timestamp(),
        ]);
    }

    /**
     * @throws StoreRefused
     */
    public function remove(ManualCharge $charge, ?string $userUuid): ManualCharge
    {
        $this->context->own($charge);
        // One conditional update, so two removals at once can't both succeed.
        $removed = ManualCharge::ofCompany($this->context->company)->whereKey($charge->uuid)
            ->whereNull('removed_at')
            ->update(['removed_by_uuid' => $userUuid, 'removed_at' => $this->context->timestamp()]);
        if ($removed === 0) {
            throw StoreRefused::refuse('charge-removed', [], 'removed_at');
        }

        return $charge->refresh();
    }
}

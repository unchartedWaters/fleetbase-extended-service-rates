<?php

namespace Fleetbase\ExtendedServiceRates\Orders;

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\Preview;
use Fleetbase\ExtendedServiceRates\Admin\PreviewInput;
use Fleetbase\ExtendedServiceRates\Admin\ProfileState;
use Fleetbase\ExtendedServiceRates\Models\ManualCharge;
use Fleetbase\ExtendedServiceRates\Models\Settings;
use Fleetbase\ExtendedServiceRates\Profile\ProfileReferences as R;
use Fleetbase\ExtendedServiceRates\Rating\ManualChargeInput;
use Fleetbase\ExtendedServiceRates\Store\StoreContext;

/**
 * Prices a RatingSubject with the profile ProfileChoice picks, through the same code the admin
 * preview uses. Rating problems come back as a 'failed' result, never as an exception.
 */
final class OrderPricer implements QuotePricer
{
    private const KEY = 'extended-service-rates.orders.';

    /**
     * @param (callable(): \DateTimeImmutable)|null $clock
     */
    public function __construct(private readonly mixed $clock = null)
    {
    }

    public function price(RatingSubject $subject): array
    {
        $company = $subject->company;
        if (Settings::of($company)?->order_rating_enabled !== true) {
            return ['status' => 'skipped', 'reason' => 'disabled'];
        }
        $choice  = ProfileChoice::for($company, $subject);
        $profile = $choice->profile;
        if ($profile === null) {
            return ['status' => 'skipped', 'reason' => 'no-profile'];
        }
        // A batch customer's order is priced for the batch whatever was bought: BatchGuard refuses its own invoice.
        if ($subject->alreadyPurchased && $choice->customer?->billing_schedule === null) {
            return ['status' => 'skipped', 'reason' => 'already-purchased'];
        }
        $pickupText = $subject->scheduledAt ?? $subject->createdAt;
        try {
            $pickup = new \DateTimeImmutable($pickupText ?? throw new \Exception(), new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return self::failed('pickup-unknown');
        }

        $clock = $this->clock === null ? null : \Closure::fromCallable($this->clock);
        try {
            $serviceRate = $subject->inputs['service_rate'] ?? null;
            if (is_string($serviceRate) === false || $serviceRate === '') {
                $state = new ProfileState(new StoreContext($company, $clock), $profile);
                $rates = R::items($state->normalized['service_rates']);
                if (count($rates) !== 1) {
                    return self::failed('service-rate-not-chosen');
                }
                $serviceRate = $rates[0]['key'];
            }
            $charges = self::stored($company, $subject->orderUuid);
            $result  = (new Preview($company, $clock))->priceFor($profile, $choice->customer, new PreviewInput([
                'service_rate'    => $serviceRate,
                'row'             => $subject->inputs['row'] ?? null,
                'attributes'      => $subject->inputs['attributes'] ?? [],
                'pickup_at'       => $pickup->format(\DATE_ATOM),
                'distance_meters' => $subject->distanceMeters,
                'entities'        => $subject->entities,
            ]), array_map(
                static fn (ManualCharge $charge): ManualChargeInput => ManualChargeInput::added($charge->charge_key, $charge->product, $charge->line_name, $charge->amount),
                $charges,
            ));
        } catch (AdminRefused $refused) {
            $problems = $refused->body['problems'] ?? null;
            $first    = is_array($problems) && is_array($problems[0] ?? null) ? $problems[0] : [];
            $key      = $first['key'] ?? null;

            return [
                'status' => 'failed',
                'key'    => is_string($key) ? $key : self::KEY . 'input-invalid',
                'params' => is_array($first['params'] ?? null) ? $first['params'] : [],
            ];
        }
        if ($result['stale'] !== null) {
            return self::failed('customer-stale');
        }
        if ($result['failed'] !== null) {
            return ['status' => 'failed'] + $result['failed'];
        }

        return [
            'status'  => 'priced',
            'quote'   => $result['quote'],
            'batch'   => $choice->customer?->billing_schedule !== null,
            'charges' => array_map(static fn (ManualCharge $charge): string => $charge->uuid, $charges),
            'profile' => $profile->key,
            'version' => $profile->current_version,
            'inputs'  => [
                'service_rate' => $serviceRate,
                'row'          => $subject->inputs['row'] ?? null,
                'attributes'   => $subject->inputs['attributes'] ?? [],
            ],
            'source'  => [
                'distance' => $subject->distanceMeters === null ? 'none' : 'order',
                'pickup'   => $subject->scheduledAt !== null ? 'scheduled_at' : 'created_at',
            ],
        ];
    }

    /**
     * The charges on the order that aren't removed, in the order they were added, billed as stored.
     *
     * @return list<ManualCharge>
     */
    private static function stored(string $company, ?string $orderUuid): array
    {
        if ($orderUuid === null) {
            return [];
        }
        $query = ManualCharge::ofCompany($company)->where('order_uuid', $orderUuid);
        $query->getQuery()->whereNull('removed_at')->orderBy('added_at')->orderBy('uuid');

        return ManualCharge::listOf($query);
    }

    /** @return array<string, mixed> */
    private static function failed(string $name): array
    {
        return ['status' => 'failed', 'key' => self::KEY . $name, 'params' => []];
    }
}

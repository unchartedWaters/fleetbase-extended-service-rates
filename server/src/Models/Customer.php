<?php

namespace Fleetbase\ExtendedServiceRates\Models;

use Fleetbase\ExtendedServiceRates\Profile\OverrideValidator;
use Fleetbase\ExtendedServiceRates\Store\StoreRefused;

/**
 * A Fleet-Ops customer set up for rating: its profile (none: the company default profile) and its
 * overrides of the profile's values.
 * customer_uuid is the Fleet-Ops contact, named as on orders. checked_version and problems record
 * the last check of the overrides against a profile version; problems is NULL when they fit.
 *
 * @property string                          $customer_uuid
 * @property string|null                     $profile_uuid
 * @property array<string, mixed>|null       $overrides
 * @property string|null                     $billing_schedule set: billed by the period, not per order
 * @property int|null                        $checked_version
 * @property list<array<string, mixed>>|null $problems
 * @property array<mixed>|null               $meta
 */
final class Customer extends RatingModel
{
    protected const PARENTS = ['profile_uuid' => Profile::class];

    protected const NULLABLE_PARENTS = ['profile_uuid'];

    protected $table = 'extended_service_rates_customers';

    protected $fillable = [
        'company_uuid',
        'customer_uuid',
        'profile_uuid',
        'overrides',
        'billing_schedule',
        'checked_version',
        'problems',
        'meta',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'overrides'       => 'array',
        'checked_version' => 'integer',
        'problems'        => 'array',
        'meta'            => 'array',
    ];

    public function profile(): ?Profile
    {
        return $this->profile_uuid === null
            ? null
            : Profile::firstOf(Profile::ofCompany($this->company_uuid)->whereKey($this->profile_uuid));
    }

    /** The customer's own profile, else the company's default. */
    public function effectiveProfile(): ?Profile
    {
        return $this->profile() ?? Settings::defaultProfile($this->company_uuid);
    }

    public function hasRateLists(): bool
    {
        return RateList::ofCompany($this->company_uuid)->where('rating_customer_uuid', $this->uuid)->exists();
    }

    protected static function booted(): void
    {
        parent::booted();
        static::saving(static function (Customer $customer): void {
            if ($customer->exists === false || $customer->isDirty(['overrides', 'profile_uuid'])) {
                $customer->checkOverrides();
            }
        });
    }

    /**
     * Overrides are checked against the profile's current version whenever they or the profile
     * change, so a save of meta alone never fails on a stale customer. The store also calls this
     * when overrides are sent again unchanged.
     *
     * @throws StoreRefused
     */
    public function checkOverrides(): void
    {
        $profile = $this->effectiveProfile();
        $version = $profile?->currentVersion();
        if ($profile === null || $version === null) {
            throw new CrossCompanyReference(self::class, 'profile_uuid');
        }
        $problems = (new OverrideValidator())->check($version->definition, $this->overrides ?? []);
        if ($problems !== []) {
            throw new StoreRefused($problems);
        }
        $this->checked_version = $version->version;
        $this->problems        = null;
    }
}

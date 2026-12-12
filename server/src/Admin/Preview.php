<?php

namespace Fleetbase\ExtendedServiceRates\Admin;

use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Models\Profile;
use Fleetbase\ExtendedServiceRates\Models\RateList;
use Fleetbase\ExtendedServiceRates\Models\RateListRow;
use Fleetbase\ExtendedServiceRates\Profile\ProfileReferences as R;
use Fleetbase\ExtendedServiceRates\Rating\RatingEngine;
use Fleetbase\ExtendedServiceRates\Rating\RatingFailed;
use Fleetbase\ExtendedServiceRates\Rating\RatingRequest;
use Fleetbase\ExtendedServiceRates\Store\StoreContext;

/**
 * The admin page's quote preview: a sample order priced by the real engine from what is stored for
 * a customer, or from the profile's global values, saving nothing.
 *
 * It gets what rating will get: the current version, the customer's overrides, and the live
 * dated changes that still fit. A stale dated change is left out and listed. A
 * customer with stale overrides gets its problems instead of a quote. A row must
 * be the customer's, of the service rate's table, and without problems.
 */
final class Preview
{
    private readonly StoreContext $context;

    private readonly Names $names;

    /**
     * @param (callable(): \DateTimeImmutable)|null $clock
     */
    public function __construct(private readonly string $company, ?callable $clock = null)
    {
        $this->context = new StoreContext($company, $clock);
        $this->names   = new Names($company);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{
     *     quote: array<string, mixed>|null,
     *     failed: array<string, mixed>|null,
     *     stale: list<array<string, mixed>>|null,
     *     skipped_changes: list<array{path: string, effective_from: string}>
     * }
     */
    public function price(array $input): array
    {
        $order    = new PreviewInput($input);
        $customer = $this->customer($input['customer'] ?? null);
        $profile  = $customer === null
            ? $this->profile($input['profile'] ?? null)
            : $customer->effectiveProfile() ?? throw AdminRefused::notFound();

        return $this->priceFor($profile, $customer, $order);
    }

    /**
     * The shared body of rating: the profile's current version, the customer's overrides (if any)
     * and the live dated changes that still fit. Preview and the order pricer both come here.
     * $stored are the charges already on the order, billed as stored.
     *
     * @param list<\Fleetbase\ExtendedServiceRates\Rating\ManualChargeInput> $stored
     *
     * @return array{
     *     quote: array<string, mixed>|null,
     *     failed: array<string, mixed>|null,
     *     stale: list<array<string, mixed>>|null,
     *     skipped_changes: list<array{path: string, effective_from: string}>
     * }
     */
    public function priceFor(Profile $profile, ?Customer $customer, PreviewInput $order, array $stored = []): array
    {
        $state    = new ProfileState($this->context, $profile);
        $changes  = [];
        $skipped  = [];
        foreach ($state->live as $change) {
            if ($change->problems === null) {
                $changes[] = [
                    'path'           => $change->path,
                    'value'          => $change->value,
                    'effective_from' => $change->effective_from,
                ];
            } else {
                $skipped[] = ['path' => $change->path, 'effective_from' => $change->effective_from];
            }
        }
        $result = ['quote' => null, 'failed' => null, 'stale' => null, 'skipped_changes' => $skipped];
        if ($customer?->problems !== null) {
            return ['stale' => $customer->problems] + $result;
        }
        $serviceRate    = $order->serviceRate();
        [$row, $labels] = $this->row($order->row(), $customer, $state, $serviceRate);
        $timezone       = $order->timezone(R::text($state->normalized['scheduling_timezone']));
        $request        = new RatingRequest(
            profile: $state->definition,
            serviceRate: $serviceRate,
            pickupAt: $order->pickupAt($timezone),
            timezone: $timezone,
            entities: $order->entities(),
            attributes: $order->attributes(),
            row: $row,
            distanceMeters: $order->distanceMeters(),
            manualCharges: [...$order->manualCharges(), ...$stored],
            overrides: $customer->overrides ?? [],
            datedChanges: $changes,
            labels: $labels,
        );
        try {
            return ['quote' => (new RatingEngine())->price($request)->toArray()] + $result;
        } catch (RatingFailed $failed) {
            return ['failed' => ['key' => $failed->key, 'params' => $failed->params]] + $result;
        }
    }

    private function customer(mixed $uuid): ?Customer
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        if (!is_string($uuid)) {
            throw AdminRefused::invalid('field-invalid', [], 'customer');
        }

        return Customer::firstOf(Customer::ofCompany($this->company)->whereKey($uuid))
            ?? throw AdminRefused::notFound();
    }

    private function profile(mixed $key): Profile
    {
        if (is_string($key) === false || $key === '') {
            throw AdminRefused::invalid('field-required', [], 'profile');
        }

        return Profile::firstOf(Profile::ofCompany($this->company)->where('key', $key))
            ?? throw AdminRefused::notFound();
    }

    /**
     * The chosen row's values, and the labels messages name the customer, rate list and row by.
     *
     * @return array{array<string, mixed>|null, array<string, string>}
     */
    private function row(?string $uuid, ?Customer $customer, ProfileState $state, string $serviceRate): array
    {
        $labels = $customer === null ? [] : [
            'customer' => $this->names->customers([$customer->customer_uuid])[$customer->customer_uuid] ?? '',
        ];
        if ($uuid === null) {
            return [null, $labels];
        }
        $row        = RateListRow::firstOf(RateListRow::ofCompany($this->company)->whereKey($uuid));
        $rateList   = $row === null
            ? null
            : RateList::firstOf(RateList::ofCompany($this->company)->whereKey($row->rate_list_uuid));
        $table = null;
        foreach (R::items($state->normalized['rating_methods']) as $rate) {
            if ($rate['key'] === $serviceRate) {
                $table = $rate['rate_structure'];
            }
        }
        $fits = $row !== null && $rateList !== null && $customer !== null
            && $rateList->rating_customer_uuid === $customer->uuid
            && $row->table_key === $table
            && $row->problems === null;
        if ($fits === false) {
            throw AdminRefused::invalid('row-not-usable', [], 'row');
        }
        /** @var RateList $rateList */
        /** @var RateListRow $row */
        $key = implode(' ', array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
            $row->key_values ?? [],
        ));

        $values = [];
        foreach ($row->values ?? [] as $column => $value) {
            $values[(string) $column] = $value;
        }

        return [$values, $labels + ['rate_list' => $rateList->label, 'row' => $key]];
    }
}

<?php

namespace Fleetbase\ExtendedServiceRates\Admin;

use Fleetbase\ExtendedServiceRates\Models\RateList;
use Fleetbase\ExtendedServiceRates\Models\RateListRow;
use Fleetbase\ExtendedServiceRates\Models\Settings;
use Fleetbase\ExtendedServiceRates\Orders\ProfileChoice;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;
use Fleetbase\ExtendedServiceRates\Profile\ProfileReferences as R;
use Fleetbase\ExtendedServiceRates\Profile\ProfileResolver;
use Fleetbase\ExtendedServiceRates\Store\StoreContext;

/**
 * What the console's order form offers for a customer: the rate methods of the profile that will
 * price the order, the customer's own rate list rows of those methods' rate structures, and the
 * profile's order attributes. Nothing is offered when order rating is off or no profile applies.
 */
final class OrderFormOptions
{
    private readonly StoreContext $context;

    public function __construct(private readonly string $company)
    {
        $this->context = new StoreContext($company);
    }

    /**
     * @return array{
     *     enabled: bool,
     *     service_rates: list<array{key: string, name: string}>,
     *     rows: list<array{uuid: string, label: string}>,
     *     attributes: list<array{key: string, label: string, type: string, choices: list<array{key: string, label: string}>, unit: string|null, service: bool, price: array{amount: int, currency: string}|null}>
     * }
     */
    public function for(?string $customerUuid): array
    {
        $none   = ['enabled' => false, 'service_rates' => [], 'rows' => [], 'attributes' => []];
        $choice = ProfileChoice::for($this->company, new RatingSubject(
            $this->company,
            null,
            $customerUuid === '' ? null : $customerUuid,
            true,
            null,
            null,
            null,
            [],
            [],
        ));
        if ($choice->profile === null || (Settings::of($this->company)->order_rating_enabled ?? false) === false) {
            return $none;
        }
        $state      = new ProfileState($this->context, $choice->profile);
        $normalized = $state->normalized;
        $resolved   = $this->resolved($state, $choice->customer === null ? [] : ($choice->customer->overrides ?? []));
        $rates      = [];
        $tables     = [];
        foreach (R::items($normalized['service_rates']) as $rate) {
            $rates[] = ['key' => R::text($rate['key']), 'name' => R::text($rate['name'])];
            if (is_string($rate['rate_structure'] ?? null)) {
                $tables[] = $rate['rate_structure'];
            }
        }
        $attributes = [];
        foreach (R::items($normalized['attributes']) as $attribute) {
            if (($attribute['scope'] ?? null) === 'order') {
                $choices = [];
                foreach (R::items($attribute['choices'] ?? []) as $option) {
                    $choices[] = ['key' => R::text($option['key']), 'label' => R::text($option['name'])];
                }
                $attributes[] = [
                    'key'     => R::text($attribute['key']),
                    'label'   => R::text($attribute['name']),
                    'type'    => R::text($attribute['type']),
                    'choices' => $choices,
                    'unit'    => is_string($attribute['unit'] ?? null) ? $attribute['unit'] : null,
                    'service' => ($attribute['service'] ?? false) === true,
                    'price'   => ($attribute['service'] ?? false) === true ? self::price($resolved, $attribute) : null,
                ];
            }
        }

        return [
            'enabled'       => true,
            'service_rates' => $rates,
            'rows'          => $choice->customer === null ? [] : $this->rows($choice->customer->uuid, $tables),
            'attributes'    => $attributes,
        ];
    }

    /**
     * The profile as the engine prices with it today: dated changes in effect, then the customer's
     * overrides.
     *
     * @param array<mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function resolved(ProfileState $state, array $overrides): array
    {
        $changes = [];
        foreach ($state->live as $change) {
            if ($change->problems === null) {
                $changes[] = ['path' => $change->path, 'value' => $change->value, 'effective_from' => $change->effective_from];
            }
        }

        return (new ProfileResolver())->resolve($state->normalized, $overrides, $changes, $state->today)['profile'];
    }

    /**
     * A service's price when it is the same on every order: its fees "by attribute" are all flat,
     * once per order, with no cap or dates, and at least one is on. Anything else depends on the
     * order, so there is no price to show.
     *
     * @param array<string, mixed> $resolved
     * @param array<string, mixed> $attribute
     *
     * @return array{amount: int, currency: string}|null
     */
    private static function price(array $resolved, array $attribute): ?array
    {
        $total = null;
        foreach (R::items($resolved['fees']) as $fee) {
            if ($fee['kind'] !== 'additional' || ($fee['attribute'] ?? null) !== $attribute['key']) {
                continue;
            }
            if ($fee['enabled'] === false) {
                continue;
            }
            $fixed = $fee['charge'] === 'per_order' && $fee['mode'] === 'flat' && is_int($fee['amount'] ?? null)
                && ($fee['minimum'] ?? null) === null && ($fee['maximum'] ?? null) === null
                && ($fee['effective_from'] ?? null) === null && ($fee['effective_until'] ?? null) === null;
            if ($fixed === false) {
                return null;
            }
            $total = ($total ?? 0) + $fee['amount'];
        }

        return $total === null ? null : ['amount' => $total, 'currency' => R::text($resolved['currency'])];
    }

    /**
     * @param list<string> $tables
     *
     * @return list<array{uuid: string, label: string}>
     */
    private function rows(string $customer, array $tables): array
    {
        $lists = [];
        foreach (RateList::listOf(RateList::ofCompany($this->company)->where('rating_customer_uuid', $customer)) as $list) {
            $lists[$list->uuid] = $list->label;
        }
        if ($lists === [] || $tables === []) {
            return [];
        }
        $query = RateListRow::ofCompany($this->company);
        $query->getQuery()->whereIn('rate_list_uuid', array_keys($lists))->whereIn('table_key', $tables)->whereNull('problems');
        $rows = [];
        foreach (RateListRow::listOf($query) as $row) {
            $key    = implode(' ', array_map(
                static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
                $row->key_values ?? [],
            ));
            $rows[] = ['uuid' => $row->uuid, 'label' => $lists[$row->rate_list_uuid] . ': ' . $key];
        }
        usort($rows, static fn (array $left, array $right): int => $left['label'] <=> $right['label']);

        return $rows;
    }
}

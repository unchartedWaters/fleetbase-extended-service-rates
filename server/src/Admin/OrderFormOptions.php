<?php

namespace Fleetbase\ExtendedServiceRates\Admin;

use Fleetbase\ExtendedServiceRates\Models\RateList;
use Fleetbase\ExtendedServiceRates\Models\RateListRow;
use Fleetbase\ExtendedServiceRates\Models\Settings;
use Fleetbase\ExtendedServiceRates\Orders\ProfileChoice;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;
use Fleetbase\ExtendedServiceRates\Profile\ProfileReferences as R;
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
     *     rating_methods: list<array{key: string, name: string}>,
     *     rows: list<array{uuid: string, label: string}>,
     *     attributes: list<array{key: string, label: string, type: string, choices: list<array{key: string, label: string}>, unit: string|null, service: bool}>
     * }
     */
    public function for(?string $customerUuid): array
    {
        $none   = ['enabled' => false, 'rating_methods' => [], 'rows' => [], 'attributes' => []];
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
        $normalized = (new ProfileState($this->context, $choice->profile))->normalized;
        $rates      = [];
        $tables     = [];
        foreach (R::items($normalized['rating_methods']) as $rate) {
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
                ];
            }
        }

        return [
            'enabled'       => true,
            'rating_methods' => $rates,
            'rows'          => $choice->customer === null ? [] : $this->rows($choice->customer->uuid, $tables),
            'attributes'    => $attributes,
        ];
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

<?php

namespace Fleetbase\ExtendedServiceRates\Admin;

use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Models\Profile;
use Fleetbase\ExtendedServiceRates\Models\RateList;
use Fleetbase\ExtendedServiceRates\Models\RateListRow;
use Fleetbase\ExtendedServiceRates\Models\Settings;
use Fleetbase\ExtendedServiceRates\Store\RateListStore;
use Fleetbase\ExtendedServiceRates\Store\StoreContext;
use Fleetbase\ExtendedServiceRates\Store\StoreRefused;
use Illuminate\Database\Eloquent\Builder;

/**
 * The admin page's customers of a profile, and one customer's overrides next to the global values,
 * its stale marks, and its rate lists and rows. The page shows overrides read-only and edits a rate list's rows
 * through RateListGrid. A loader saves a customer's profile and overrides here, then its rate lists' rows
 * through RateListGrid.
 */
final class Customers
{
    public const PER_PAGE = 50;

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
     * One page of the profile's customers. $query keeps those whose name contains it (any case),
     * $stale only those with problems, and $sort is "name" or "-name". total counts the customers
     * kept. A page past the last is the last.
     *
     * @return array{customers: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(
        string $profileKey,
        int $page = 1,
        int $perPage = self::PER_PAGE,
        string $query = '',
        bool $stale = false,
        string $sort = 'name',
    ): array {
        $profile = Profile::firstOf(Profile::ofCompany($this->company)->where('key', $profileKey))
            ?? throw AdminRefused::notFound();
        $perPage   = max(1, min(self::PER_PAGE, $perPage));
        $onDefault = Settings::of($this->company)?->default_profile_uuid === $profile->uuid;
        // A customer with no profile of its own is on the company default.
        $found = Customer::ofCompany($this->company)->where(
            static function (Builder $query) use ($onDefault, $profile): void {
                $query->where('profile_uuid', $profile->uuid);
                if ($onDefault) {
                    $query->orWhereNull('profile_uuid');
                }
            },
        );
        if ($stale) {
            $found->whereNotNull('problems');
        }
        [$order, $names] = $this->ordered($found, trim($query), $sort === '-name');
        $total           = count($order);
        $page            = max(1, min($page, intdiv($total + $perPage - 1, $perPage)));
        $pageUuids       = array_slice(array_keys($order), ($page - 1) * $perPage, $perPage);
        $customers       = Customer::listOf(Customer::ofCompany($this->company)->whereKey($pageUuids));
        $position        = array_flip($pageUuids);
        usort(
            $customers,
            static fn (Customer $left, Customer $right): int => $position[$left->uuid] <=> $position[$right->uuid],
        );
        $rateListQuery = RateList::ofCompany($this->company);
        $rateListQuery->getQuery()->whereIn('rating_customer_uuid', $pageUuids);
        $rateLists     = Counts::by($rateListQuery, 'rating_customer_uuid');
        $keys          = [];
        foreach (Profile::listOf(Profile::ofCompany($this->company)) as $each) {
            $keys[$each->uuid] = $each->key;
        }

        return [
            'customers' => array_map(fn (Customer $customer): array => [
                'uuid'                  => $customer->uuid,
                'customer_uuid'         => $customer->customer_uuid,
                'name'                  => $names[$customer->customer_uuid] ?? '',
                'uses_default'          => $customer->profile_uuid === null,
                'profile'               => $customer->profile_uuid === null ? null : ($keys[$customer->profile_uuid] ?? null),
                'overrides'             => count($customer->overrides ?? []),
                'rate_lists'            => $rateLists[$customer->uuid] ?? 0,
                'checked_version'       => $customer->checked_version,
                'problems'              => $customer->problems,
            ], $customers),
            'total'     => $total,
            'page'      => $page,
            'per_page'  => $perPage,
        ];
    }

    /**
     * Up to 20 of the company's Fleet-Ops customers (contacts of type customer, not deleted) whose name
     * contains $query, in name order, each with where it is now: "here" (on this profile), "default"
     * (on the company default, which may be this profile, and can be added to it) or "other" (on the
     * named profile). A customer with no record yet is on the company default.
     *
     * @return list<array{uuid: string, name: string, where: string, profile: string|null}>
     */
    public function find(string $profileKey, string $query): array
    {
        $profile = Profile::firstOf(Profile::ofCompany($this->company)->where('key', $profileKey))
            ?? throw AdminRefused::notFound();
        $onDefault = Settings::of($this->company)?->default_profile_uuid === $profile->uuid;
        $found     = (new Profile())->getConnection()->table('contacts')
            ->where('company_uuid', $this->company)
            ->where('type', 'customer')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->orderBy('uuid')
            ->limit(20);
        $contains = trim($query);
        if ($contains !== '') {
            // Escaped, so a typed % or _ is a letter and not a wildcard.
            $found->whereRaw("name like ? escape '!'", ['%' . preg_replace('/[!%_]/', '!$0', $contains) . '%']);
        }
        $contacts = [];
        foreach ($found->get(['uuid', 'name']) as $row) {
            if (is_string($row->uuid ?? null)) {
                $contacts[$row->uuid] = is_string($row->name ?? null) ? $row->name : '';
            }
        }
        $keys = [];
        foreach (Profile::listOf(Profile::ofCompany($this->company)) as $each) {
            $keys[$each->uuid] = $each->key;
        }
        $query    = Customer::ofCompany($this->company);
        $query->getQuery()->whereIn('customer_uuid', array_keys($contacts));
        $profiles = [];
        foreach (Customer::listOf($query) as $customer) {
            $profiles[$customer->customer_uuid] = $customer->profile_uuid;
        }
        $list = [];
        foreach ($contacts as $uuid => $name) {
            $on   = $profiles[$uuid] ?? null;
            // Only a record puts a customer on the default profile for good; one with no record yet can be added to it.
            $at   = match (true) {
                $on === $profile->uuid || ($on === null && $onDefault && array_key_exists($uuid, $profiles))  => 'here',
                $on === null                                                                                  => 'default',
                default                                                                                       => 'other',
            };
            $list[] = [
                'uuid'    => (string) $uuid,
                'name'    => $name,
                'where'   => $at,
                'profile' => $at === 'here' ? $profile->key : ($on === null ? null : ($keys[$on] ?? null)),
            ];
        }

        return $list;
    }

    /**
     * The customers' uuids in name order, each with a sort key, and the names of their contacts.
     * The name lives in Fleet-Ops' table, so all of the profile's customers (uuids only) are read,
     * named, filtered and sorted before one page is loaded.
     *
     * @param Builder<Customer> $found
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function ordered(Builder $found, string $contains, bool $descending): array
    {
        $uuids = [];
        foreach ($found->getQuery()->get(['uuid', 'customer_uuid']) as $row) {
            if (is_string($row->uuid ?? null) && is_string($row->customer_uuid ?? null)) {
                $uuids[$row->uuid] = $row->customer_uuid;
            }
        }
        $names = $this->names->customers(array_values($uuids));
        $order = [];
        foreach ($uuids as $uuid => $contact) {
            $name = $names[$contact] ?? '';
            if ($contains === '' || mb_stripos($name, $contains) !== false) {
                $order[$uuid] = mb_strtolower($name) . "\0" . $uuid;
            }
        }
        $descending ? arsort($order) : asort($order);

        return [$order, $names];
    }

    /**
     * Puts a Fleet-Ops customer (a contact of type customer, of this company) on a profile (null: the
     * company default), or updates its overrides: null keeps the stored ones, [] clears them. A money or percent
     * override ten or more times away from the global value is refused as a likely unit slip,
     * unless $acceptLargeChange.
     *
     * @param array<string, mixed>|null $overrides
     *
     * @return array<string, mixed> the customer, as show() returns it
     */
    public function save(string $customerUuid, ?string $profileKey, ?array $overrides, bool $acceptLargeChange = false): array
    {
        $profile = $profileKey === null
            ? null
            : Profile::firstOf(Profile::ofCompany($this->company)->where('key', $profileKey)) ?? throw AdminRefused::notFound();
        // Adding a customer that has no record to the default profile keeps it on the default, whichever profile that is later.
        if ($profile !== null && $profile->uuid === Settings::of($this->company)?->default_profile_uuid
            && Customer::firstOf(Customer::ofCompany($this->company)->where('customer_uuid', $customerUuid)) === null) {
            $profile = null;
        }
        try {
            $customer = (new RateListStore($this->context))->saveCustomer(
                $customerUuid,
                $profile,
                $overrides,
                null,
                $acceptLargeChange,
            );
        } catch (StoreRefused $refused) {
            throw AdminRefused::fromStore($refused);
        }

        return $this->show($customer->uuid);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $uuid): array
    {
        $customer = Customer::firstOf(Customer::ofCompany($this->company)->whereKey($uuid))
            ?? throw AdminRefused::notFound();
        $profile  = $customer->effectiveProfile() ?? throw AdminRefused::notFound();
        $state    = new ProfileState($this->context, $profile);
        $paths    = array_map(
            static fn (int|string $path): string => (string) $path,
            array_keys($customer->overrides ?? []),
        );
        sort($paths);

        return [
            'uuid'            => $customer->uuid,
            'customer_uuid'   => $customer->customer_uuid,
            'name'            => $this->names->customers([$customer->customer_uuid])[$customer->customer_uuid] ?? '',
            'profile'         => [
                'key'             => $profile->key,
                'name'            => $profile->name,
                'currency'        => $profile->currency,
                'current_version' => $profile->current_version,
                'columns'         => self::columns($state->normalized),
                'tables'          => self::tables($state->normalized),
            ],
            'uses_default'    => $customer->profile_uuid === null,
            'checked_version' => $customer->checked_version,
            'problems'        => $customer->problems,
            'overrides'       => array_map(static fn (string $path): array => [
                'path'    => $path,
                'value'   => ($customer->overrides ?? [])[$path] ?? null,
                'default' => $state->globalValue($path),
                'change'  => $state->changeInEffect($path),
            ], $paths),
            'rate_lists'           => $this->rateLists($customer),
        ];
    }

    /**
     * Each rate structure's column types, so the console shows money columns in the profile's
     * currency.
     *
     * @param array<string, mixed> $normalized
     *
     * @return array<string, array<string, string>>
     */
    private static function columns(array $normalized): array
    {
        $tables = [];
        foreach (is_array($normalized['rate_structures'] ?? null) ? $normalized['rate_structures'] : [] as $table) {
            if (is_array($table) === false || is_string($table['key'] ?? null) === false) {
                continue;
            }
            $columns = [];
            foreach (is_array($table['columns'] ?? null) ? $table['columns'] : [] as $column) {
                if (is_array($column) && is_string($column['key'] ?? null) && is_string($column['type'] ?? null)) {
                    $columns[$column['key']] = $column['type'];
                }
            }
            $tables[$table['key']] = $columns;
        }

        return $tables;
    }

    /**
     * Each rate structure's layout, for the grid: its columns in order and its row key.
     *
     * @param array<string, mixed> $normalized
     *
     * @return list<array<string, mixed>>
     */
    private static function tables(array $normalized): array
    {
        $tables = [];
        foreach (is_array($normalized['rate_structures'] ?? null) ? $normalized['rate_structures'] : [] as $table) {
            if (is_array($table) === false || is_string($table['key'] ?? null) === false) {
                continue;
            }
            $columns = [];
            foreach (is_array($table['columns'] ?? null) ? $table['columns'] : [] as $column) {
                if (is_array($column) && is_string($column['key'] ?? null) && is_string($column['type'] ?? null)) {
                    $columns[] = [
                        'key'      => $column['key'],
                        'name'     => is_string($column['name'] ?? null) ? $column['name'] : null,
                        'type'     => $column['type'],
                        'required' => ($column['required'] ?? false) === true,
                    ];
                }
            }
            $tables[] = ['key' => $table['key'], 'columns' => $columns, 'row_key' => array_values(array_filter(is_array($table['row_key'] ?? null) ? $table['row_key'] : [], 'is_string'))];
        }

        return $tables;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rateLists(Customer $customer): array
    {
        $query = RateList::ofCompany($this->company)->where('rating_customer_uuid', $customer->uuid);
        $query->getQuery()->orderBy('label');
        $rateLists      = RateList::listOf($query);
        $rows           = [];
        $query          = RateListRow::ofCompany($this->company);
        $rateListUuids  = array_map(static fn (RateList $rateList): string => $rateList->uuid, $rateLists);
        $query->getQuery()->whereIn('rate_list_uuid', $rateListUuids);
        foreach (RateListRow::listOf($query) as $row) {
            $rows[$row->rate_list_uuid][] = $row;
        }

        return array_map(static function (RateList $rateList) use ($rows): array {
            $own    = $rows[$rateList->uuid] ?? [];
            $tokens = [];
            foreach ($own as $row) {
                $tokens[$row->table_key][] = $row;
            }
            usort($own, static fn (RateListRow $left, RateListRow $right): int => [
                $left->table_key,
                json_encode($left->key_values),
            ] <=> [$right->table_key, json_encode($right->key_values)]);

            return [
                'uuid'   => $rateList->uuid,
                'label'  => $rateList->label,
                // What a grid sends back with a replace, so it can't delete rows it never saw.
                'tokens' => array_map(RateListGrid::token(...), $tokens),
                'rows'   => array_map(static fn (RateListRow $row): array => [
                    'uuid'            => $row->uuid,
                    'table_key'       => $row->table_key,
                    'key_values'      => $row->key_values,
                    'values'          => $row->values,
                    'checked_version' => $row->checked_version,
                    'problems'        => $row->problems,
                ], $own),
            ];
        }, $rateLists);
    }
}

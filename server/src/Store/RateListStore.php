<?php

namespace Fleetbase\ExtendedServiceRates\Store;

use Fleetbase\ExtendedServiceRates\Models\CrossCompanyReference;
use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Models\Profile;
use Fleetbase\ExtendedServiceRates\Models\RateList;
use Fleetbase\ExtendedServiceRates\Models\RateListRow;
use Fleetbase\ExtendedServiceRates\Models\Settings;
use Fleetbase\ExtendedServiceRates\Profile\Problem;
use Illuminate\Support\Str;

/**
 * Customers, their overrides, rate lists and rows, for RatingStore. A customer's overrides are
 * checked by the Customer model when they or its profile change; rows are checked here, every row
 * before any is written.
 */
final class RateListStore
{
    public const MAX_ROWS_PER_RATE_LIST = 2000;

    public const MAX_ROWS_PER_CALL = 5000;

    private const INSERT_CHUNK = 200;

    public function __construct(private readonly StoreContext $context)
    {
    }

    /**
     * @param array<string, mixed>|null $overrides
     * @param array<mixed>|null         $meta
     *
     * @throws StoreRefused
     */
    public function saveCustomer(
        string $customerUuid,
        ?Profile $profile,
        ?array $overrides,
        ?array $meta,
        bool $acceptLargeChange = false,
    ): Customer {
        // A customer with no profile of its own is priced on the company default.
        $effective = $profile ?? Settings::defaultProfile($this->context->company)
            ?? throw StoreRefused::refuse('no-default-profile', [], 'profile');
        $this->context->own($effective);
        $this->context->checkMeta($meta);
        if ($this->isCustomer($customerUuid) === false) {
            throw StoreRefused::refuse('not-a-customer', [], 'customer_uuid');
        }

        $save = function () use ($customerUuid, $profile, $effective, $overrides, $meta, $acceptLargeChange): Customer {
            if ($this->context->lock($effective)->archived_at !== null) {
                throw StoreRefused::refuse('profile-archived', [], 'profile');
            }
            $customer = Customer::firstOf(
                Customer::ofCompany($this->context->company)->where('customer_uuid', $customerUuid),
            ) ?? new Customer(['company_uuid' => $this->context->company, 'customer_uuid' => $customerUuid]);
            if ($customer->exists && $customer->profile_uuid !== $profile?->uuid && $customer->hasRateLists()) {
                throw StoreRefused::refuse('customer-has-rate-lists', [], 'profile_uuid');
            }
            $stored                 = $customer->profile_uuid === $profile?->uuid ? $customer->overrides ?? [] : [];
            $customer->profile_uuid = $profile?->uuid;
            if ($overrides !== null) {
                $customer->overrides = $overrides;
                $customer->checkOverrides();
                (new TimelineCheck($this->context))->checkOverrides(
                    $effective,
                    $this->context->current($effective)['normalized'],
                    $customerUuid,
                    $stored,
                    $overrides,
                );
            }
            if ($overrides !== null && $acceptLargeChange === false) {
                SlipCheck::run($this->context->current($effective)['normalized'], $overrides, $stored);
            }
            if ($meta !== null) {
                $customer->meta = $meta;
            }
            $customer->save();

            return $customer;
        };

        return $this->context->transaction($save);
    }

    /**
     * The profile's customers with an override at a path, which a dated change of that path
     * won't reach.
     *
     * @return list<Customer>
     */
    public function withOverride(Profile $profile, string $path): array
    {
        $this->context->own($profile);
        $customers = Customer::listOf(
            Customer::ofCompany($this->context->company)->where('profile_uuid', $profile->uuid),
        );

        return array_values(array_filter(
            $customers,
            static fn (Customer $customer): bool => array_key_exists($path, $customer->overrides ?? []),
        ));
    }

    /**
     * @param array<mixed>|null $meta
     *
     * @throws StoreRefused
     */
    public function saveRateList(Customer $customer, string $label, ?array $meta): RateList
    {
        $this->context->own($customer);
        $this->context->checkMeta($meta);

        $rateList = RateList::firstOf(
            RateList::ofCompany($this->context->company)
                ->where('rating_customer_uuid', $customer->uuid)->where('label', $label),
        ) ?? new RateList([
            'company_uuid'          => $this->context->company,
            'rating_customer_uuid'  => $customer->uuid,
            'label'                 => $label,
        ]);
        if ($meta !== null) {
            $rateList->meta = $meta;
        }
        $rateList->save();

        return $rateList;
    }

    /**
     * Upserts rows of one rate structure on a rate list, on their keys. Every row is checked against the
     * current version first; one bad row refuses the whole call and nothing is written. An existing
     * row keeps its uuid and key. With $replace the table's other rows on the rate list are deleted in
     * the same transaction, so the call leaves exactly the rows sent.
     *
     * @param list<array{values: array<mixed>, meta?: array<mixed>|null}> $rows
     *
     * @return list<RateListRow>
     *
     * @throws StoreRefused
     */
    public function saveRows(RateList $rateList, string $tableKey, array $rows, bool $replace = false): array
    {
        $this->context->own($rateList);
        if (count($rows) > self::MAX_ROWS_PER_CALL) {
            throw StoreRefused::refuse('too-many-rows', ['max' => self::MAX_ROWS_PER_CALL]);
        }
        // Rows are inserted without the model's check, so the rate list is read back as the company's.
        $rateList     = RateList::firstOf(RateList::ofCompany($this->context->company)->whereKey($rateList->uuid))
            ?? throw new CrossCompanyReference(RateList::class, 'uuid');
        $customer = $rateList->customer();
        $profile  = $customer?->effectiveProfile();
        if ($customer === null || $profile === null) {
            throw new CrossCompanyReference(RateList::class, 'rating_customer_uuid');
        }

        return $this->context->transaction(function () use ($rateList, $tableKey, $rows, $profile, $replace): array {
            $current = $this->context->current($this->context->lock($profile));
            $table   = RowCheck::table($current['normalized'], $tableKey);
            if ($table === null) {
                throw StoreRefused::refuse('row-unknown-table', ['table' => $tableKey], 'table_key');
            }
            $checked  = $this->check($table, $rows, $current['normalized']);
            $existing = $this->existing($rateList, $tableKey);
            $kept     = $replace ? array_intersect_key($existing, $checked) : $existing;
            $total    = RateListRow::ofCompany($this->context->company)
                ->where('rate_list_uuid', $rateList->uuid)->count()
                - count($existing) + count($kept) + count(array_diff_key($checked, $existing));
            if ($total > self::MAX_ROWS_PER_RATE_LIST) {
                throw StoreRefused::refuse('too-many-rows-on-rate-list', ['max' => self::MAX_ROWS_PER_RATE_LIST]);
            }

            if ($replace) {
                $this->remove(array_diff_key($existing, $checked));
            }
            $this->write($rateList, $tableKey, $checked, $existing, $current['version']);
            $saved = $this->existing($rateList, $tableKey);

            return array_map(static fn (string $key) => $saved[$key], array_keys($checked));
        });
    }

    /**
     * @param array<string, RateListRow> $rows
     */
    private function remove(array $rows): void
    {
        $uuids = array_map(static fn (RateListRow $row): string => $row->uuid, array_values($rows));
        foreach (array_chunk($uuids, self::INSERT_CHUNK) as $chunk) {
            RateListRow::ofCompany($this->context->company)->whereIn('uuid', $chunk)->delete();
        }
    }

    /**
     * The rate list's rows of one table, by row key.
     *
     * @return array<string, RateListRow>
     */
    private function existing(RateList $rateList, string $tableKey): array
    {
        $query = RateListRow::ofCompany($this->context->company)
            ->where('rate_list_uuid', $rateList->uuid)
            ->where('table_key', $tableKey);
        $rows = [];
        foreach (RateListRow::listOf($query) as $row) {
            $rows[$row->row_key] = $row;
        }

        return $rows;
    }

    /**
     * Writes checked rows. New rows are inserted together, in chunks; the rate list was already checked
     * as the company's, so the model's per-row check isn't needed. An existing row is saved only
     * when something changed, and keeps its uuid, key and key values.
     *
     * @param array<string, array{key: list<mixed>, values: array<mixed>, meta?: array<mixed>|null}> $checked
     * @param array<string, RateListRow>                                                             $existing
     */
    private function write(RateList $rateList, string $tableKey, array $checked, array $existing, int $version): void
    {
        $now    = (new RateListRow())->freshTimestampString();
        $insert = [];
        foreach ($checked as $key => $row) {
            $model = $existing[$key] ?? null;
            if ($model === null) {
                $insert[] = [
                    'uuid'             => (string) Str::uuid(),
                    'company_uuid'     => $this->context->company,
                    'rate_list_uuid'   => $rateList->uuid,
                    'table_key'        => $tableKey,
                    'row_key'          => $key,
                    'key_values'       => json_encode($row['key']),
                    'values'           => json_encode($row['values']),
                    'checked_version'  => $version,
                    'problems'         => null,
                    'meta'             => isset($row['meta']) ? json_encode($row['meta']) : null,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ];
                continue;
            }
            if ($this->unchanged($model, $row, $version)) {
                continue;
            }
            $model->values          = $row['values'];
            $model->checked_version = $version;
            $model->problems        = null;
            if (array_key_exists('meta', $row)) {
                $model->meta = $row['meta'];
            }
            $model->save();
        }
        foreach (array_chunk($insert, self::INSERT_CHUNK) as $chunk) {
            RateListRow::query()->insert($chunk);
        }
    }

    /**
     * Whether a stored row already holds what was sent, checked against this version. Values are
     * compared canonically, since MySQL hands JSON objects back with their keys reordered.
     *
     * @param array{key: list<mixed>, values: array<mixed>, meta?: array<mixed>|null} $row
     */
    private function unchanged(RateListRow $model, array $row, int $version): bool
    {
        $meta = array_key_exists('meta', $row) === false
            || Canonical::json($model->meta) === Canonical::json($row['meta']);

        return $meta
            && $model->checked_version === $version
            && $model->problems === null
            && Canonical::json($model->values) === Canonical::json($row['values']);
    }

    /**
     * @param array<string, mixed>                                        $table
     * @param list<array{values: array<mixed>, meta?: array<mixed>|null}> $rows
     * @param array<string, mixed>                                        $profile the normalized profile
     *
     * @return array<string, array{key: list<mixed>, values: array<mixed>, meta?: array<mixed>|null}> by row key
     *
     * @throws StoreRefused
     */
    private function check(array $table, array $rows, array $profile): array
    {
        /** @var list<Problem> $problems */
        $problems = [];
        $checked  = [];
        foreach ($rows as $index => $row) {
            $found = RowCheck::check($table, $row['values'], "$index.values", $profile);
            if (array_key_exists('meta', $row)) {
                $found = [...$found, ...$this->metaProblems($row['meta'], "$index.meta")];
            }
            if ($found !== []) {
                $problems = [...$problems, ...$found];
                continue;
            }
            $keyValues = RowCheck::keyValues($table, $row['values']);
            $hash      = RowCheck::hash($keyValues);
            if (isset($checked[$hash])) {
                $problems[] = StoreRefused::problem('duplicate-row', [], "$index.values");
                continue;
            }
            $checked[$hash] = ['key' => $keyValues] + $row;
        }
        if ($problems !== []) {
            throw new StoreRefused($problems);
        }

        return $checked;
    }

    /**
     * @param array<mixed>|null $meta
     *
     * @return list<Problem>
     */
    private function metaProblems(?array $meta, string $path): array
    {
        try {
            $this->context->checkMeta($meta, $path);
        } catch (StoreRefused $refused) {
            return $refused->problems;
        }

        return [];
    }

    /**
     * A Fleet-Ops contact of type customer, of this company and not deleted. Read from the table,
     * since the extension doesn't depend on Fleet-Ops' models.
     */
    private function isCustomer(string $uuid): bool
    {
        return $this->context->connection()->table('contacts')
            ->where('uuid', $uuid)
            ->where('company_uuid', $this->context->company)
            ->where('type', 'customer')
            ->whereNull('deleted_at')
            ->exists();
    }
}

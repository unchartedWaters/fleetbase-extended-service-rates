<?php

use Fleetbase\ExtendedServiceRates\Profile\InvalidProfile;
use Fleetbase\ExtendedServiceRates\Profile\ProfileValidator;
use Fleetbase\ExtendedServiceRates\Tests\Support\Profiles;

// The profile checks. Each case changes one thing in the example profile and expects a problem
// at that path with that key.

test('the example profile has no problems', function () {
    expect((new ProfileValidator())->check(Profiles::example()))->toBe([]);
});

test('normalize fills in optional fields with their defaults', function () {
    $profile = Profiles::example();
    unset(
        $profile['holiday_lists'],
        $profile['fees'][2]['minimum'],
        $profile['fees'][2]['enabled'],
        $profile['fees'][2]['if_missing'],
    );
    unset($profile['rating_methods'][1]['per_meter']['base_fee'], $profile['manual_charges'][1]['amount']);

    $normalized = (new ProfileValidator())->normalize($profile);

    expect($normalized['holiday_lists'])->toBe([])
        ->and($normalized['fees'][2]['minimum'])->toBeNull()
        ->and($normalized['fees'][2]['enabled'])->toBeTrue()
        ->and($normalized['fees'][2]['if_missing'])->toBe('stop')
        ->and($normalized['rating_methods'][1]['per_meter']['base_fee'])->toBe(0)
        ->and($normalized['manual_charges'][1]['amount'])->toBeNull()
        ->and($normalized['manual_charges'][0]['quantity']['step'])->toBe('0.25')
        ->and($normalized['entity_types'][0])->toBe(['key' => 'standard', 'name' => 'Standard', 'own_price' => null])
        ->and($normalized['entity_types'][1]['own_price'])
        ->toBe(['column' => 'separate_price', 'product' => 'SEPARATE']);
});

test('normalize refuses an invalid profile with every problem', function () {
    $profile = Profiles::set(Profiles::example(), 'currency', 'usd');
    $profile = Profiles::set($profile, 'distance_unit', 'yd');

    try {
        (new ProfileValidator())->normalize($profile);
        $this->fail('The profile should have been refused.');
    } catch (InvalidProfile $invalid) {
        expect(array_map(static fn ($problem) => $problem->path, $invalid->problems))
            ->toBe(['currency', 'distance_unit']);
    }
});

test('an entity type with own_price null counts in the tiers', function () {
    $profile = Profiles::set(Profiles::example(), 'entity_types.1.own_price', null);

    expect((new ProfileValidator())->check($profile))->toBe([])
        ->and((new ProfileValidator())->normalize($profile)['entity_types'][1]['own_price'])->toBeNull();
});

test('a tiered service rate needs no rate structure when no entity type has its own price', function () {
    $profile = Profiles::set(Profiles::example(), 'entity_types', [['key' => 'standard', 'name' => 'Standard']]);
    $profile = Profiles::set($profile, 'rating_methods.0.rate_structure', null);
    $profile = Profiles::set($profile, 'rating_methods.0.line_name', ['text' => 'Tiered delivery']);
    $profile = Profiles::set($profile, 'rating_methods.0.tiers', [['up_to' => null, 'price' => ['value' => 2700]]]);

    expect((new ProfileValidator())->check($profile))->toBe([]);
});

test('a problem in one part of the profile', function (string $path, mixed $value, string $problemPath, string $key) {
    if ($value === '__remove__') {
        $profile = Profiles::remove(Profiles::example(), $path);
    } else {
        $profile = Profiles::set(Profiles::example(), $path, $value);
    }
    $problems = (new ProfileValidator())->check($profile);

    expect(array_map(static fn ($problem) => [$problem->path, $problem->key], $problems))
        ->toContain([$problemPath, 'extended-service-rates.profile.' . $key]);
})->with([
    // Top level and conventions.
    'unknown top-level field'      => ['colour', 'red', 'colour', 'unknown-field'],
    'missing currency'             => ['currency', '__remove__', 'currency', 'missing-field'],
    'lowercase currency'           => ['currency', 'usd', 'currency', 'wrong-type'],
    'unknown timezone'             => ['scheduling_timezone', 'Mars/Olympus', 'scheduling_timezone', 'wrong-type'],
    'currency with a newline'      => ['currency', "USD\n", 'currency', 'wrong-type'],
    'key with a newline'           => ['attributes.0.key', "extra\n", 'attributes.0.key', 'wrong-type'],
    'code with a newline'          => ['products.0.code', "TIERED\n", 'products.0.code', 'wrong-type'],
    'time with a newline'          => [
        'fees.2.window',
        ['from' => "21:00\n", 'to' => '06:00'],
        'fees.2.window.from',
        'wrong-type',
    ],
    'date with a newline'          => ['fees.2.effective_from', "2027-12-25\n", 'fees.2.effective_from', 'wrong-type'],
    'number with a newline'        => [
        'fees.1.thresholds',
        [['over' => "30\n", 'amount' => 40]],
        'fees.1.thresholds.0.over',
        'wrong-type',
    ],
    'distance unit'                => ['distance_unit', 'yd', 'distance_unit', 'not-one-of'],
    'no products'                  => ['products', [], 'products', 'too-few'],
    'products not a list'          => ['products', ['a' => 1], 'products', 'wrong-type'],
    'too many products'            => [
        'products',
        array_map(static fn ($n) => ['code' => "P$n", 'name' => 'P'], range(1, 51)),
        'products',
        'too-many',
    ],
    'duplicate product'            => ['products.1.code', 'TIERED', 'products.1.code', 'duplicate'],
    'bad product code'             => ['products.0.code', 'has space', 'products.0.code', 'wrong-type'],
    'long name'                    => ['products.0.name', str_repeat('a', 256), 'products.0.name', 'too-long'],
    'empty name'                   => ['products.0.name', '', 'products.0.name', 'too-short'],
    'unknown product field'        => ['products.0.price', 1, 'products.0.price', 'unknown-field'],
    // Attributes.
    'bad attribute key'            => ['attributes.0.key', 'Extra', 'attributes.0.key', 'wrong-type'],
    'attribute type'               => ['attributes.0.type', 'text', 'attributes.0.type', 'not-one-of'],
    'choices on a boolean'         => [
        'attributes.0.choices',
        [['key' => 'a', 'name' => 'A']],
        'attributes.0.choices',
        'unknown-field',
    ],
    'required for unknown rate'    => [
        'attributes.0.required_for',
        ['nope'],
        'attributes.0.required_for.0',
        'unknown-reference',
    ],
    'required as a list'           => [
        'attributes.0.required',
        ['tiered'],
        'attributes.0.required',
        'wrong-type',
    ],
    'required and required for'    => [
        'attributes.0',
        [
            'key'          => 'extra',
            'name'         => 'Extra handling',
            'scope'        => 'order',
            'type'         => 'boolean',
            'required'     => true,
            'required_for' => ['tiered'],
        ],
        'attributes.0.required_for',
        'required-and-required-for',
    ],
    'service on an entity attribute' => [
        'attributes.0',
        ['key' => 'extra', 'name' => 'Extra', 'scope' => 'entity', 'type' => 'boolean', 'service' => true],
        'attributes.0.service',
        'service-needs-order-scope',
    ],
    'service on a choice'          => [
        'attributes.0',
        ['key' => 'extra', 'name' => 'Extra', 'scope' => 'order', 'type' => 'choice', 'service' => true, 'choices' => [['key' => 'a', 'name' => 'A']]],
        'attributes.0.service',
        'unknown-field',
    ],
    'choice with no choices'       => [
        'attributes.0',
        ['key' => 'size', 'name' => 'Size', 'scope' => 'order', 'type' => 'choice'],
        'attributes.0.choices',
        'missing-field',
    ],
    // Entity types.
    'default type unknown'         => ['default_entity_type', 'nope', 'default_entity_type', 'unknown-reference'],
    'own price without column'     => [
        'entity_types.1.own_price.column',
        '__remove__',
        'entity_types.1.own_price.column',
        'missing-field',
    ],
    'own price without product'    => [
        'entity_types.1.own_price.product',
        '__remove__',
        'entity_types.1.own_price.product',
        'missing-field',
    ],
    'own price not an object'      => [
        'entity_types.1.own_price',
        'separate_price',
        'entity_types.1.own_price',
        'wrong-type',
    ],
    'own price empty'              => [
        'entity_types.1.own_price',
        [],
        'entity_types.1.own_price.column',
        'missing-field',
    ],
    'own price a list'             => [
        'entity_types.1.own_price',
        ['separate_price', 'SEPARATE'],
        'entity_types.1.own_price',
        'wrong-type',
    ],
    'own price column unknown'     => [
        'entity_types.1.own_price.column',
        'nope',
        'entity_types.1.own_price.column',
        'unknown-reference',
    ],
    'own price column not money'   => [
        'entity_types.1.own_price.column',
        'code',
        'entity_types.1.own_price.column',
        'column-wrong-type',
    ],
    'own price product unknown'    => [
        'entity_types.1.own_price.product',
        'NOPE',
        'entity_types.1.own_price.product',
        'unknown-product',
    ],
    'unknown own price field'      => [
        'entity_types.1.own_price.amount',
        900,
        'entity_types.1.own_price.amount',
        'unknown-field',
    ],
    // The old `priced` field is refused, so a profile written for it fails loudly instead of losing its own prices.
    'old priced field'             => ['entity_types.0.priced', 'tiers', 'entity_types.0.priced', 'unknown-field'],
    'column beside own price'      => [
        'entity_types.1.column',
        'separate_price',
        'entity_types.1.column',
        'unknown-field',
    ],
    // Rate structures.
    'row key not a column'         => [
        'rate_structures.0.row_key',
        ['nope'],
        'rate_structures.0.row_key.0',
        'unknown-reference',
    ],
    'row key not required'         => [
        'rate_structures.0.row_key',
        ['separate_price'],
        'rate_structures.0.row_key.0',
        'row-key-not-required',
    ],
    'column type'                  => [
        'rate_structures.0.columns.0.type',
        'date',
        'rate_structures.0.columns.0.type',
        'not-one-of',
    ],
    'duplicate column'             => [
        'rate_structures.0.columns.1.key',
        'code',
        'rate_structures.0.columns.1.key',
        'duplicate',
    ],
    // Service rates.
    'unknown method'               => ['rating_methods.0.method', 'per_stop', 'rating_methods.0.method', 'not-one-of'],
    'tiers without a table'        => [
        'rating_methods.0.rate_structure',
        null,
        'rating_methods.0.rate_structure',
        'tiers-need-rate-structure',
    ],
    'unknown rate structure'           => [
        'rating_methods.0.rate_structure',
        'nope',
        'rating_methods.0.rate_structure',
        'unknown-reference',
    ],
    'unknown service product'      => ['rating_methods.0.product', 'NOPE', 'rating_methods.0.product', 'unknown-product'],
    'field of another method'      => [
        'rating_methods.0.per_meter',
        ['rate' => 1, 'maximum_distance' => 10, 'rounding' => 'up'],
        'rating_methods.0.per_meter',
        'unknown-field',
    ],
    'no tiers'                     => ['rating_methods.0.tiers', [], 'rating_methods.0.tiers', 'too-few'],
    'open tier not last'           => [
        'rating_methods.0.tiers.0.up_to',
        null,
        'rating_methods.0.tiers.0.up_to',
        'open-tier-not-last',
    ],
    'tiers not increasing'         => [
        'rating_methods.0.tiers.1.up_to',
        ['value' => 2],
        'rating_methods.0.tiers.1.up_to',
        'not-increasing',
    ],
    'tier up to zero'              => [
        'rating_methods.0.tiers.0.up_to',
        ['value' => 0],
        'rating_methods.0.tiers.0.up_to.value',
        'out-of-range',
    ],
    'tier column unknown'          => [
        'rating_methods.0.tiers.0.price',
        ['column' => 'nope'],
        'rating_methods.0.tiers.0.price.column',
        'unknown-reference',
    ],
    'tier price column not money'  => [
        'rating_methods.0.tiers.0.price',
        ['column' => 'code'],
        'rating_methods.0.tiers.0.price.column',
        'column-wrong-type',
    ],
    'tier price both kinds'        => [
        'rating_methods.0.tiers.0.price',
        ['column' => 'first', 'value' => 1],
        'rating_methods.0.tiers.0.price',
        'needs-exactly-one',
    ],
    'line name not text column'    => [
        'rating_methods.0.line_name',
        ['column' => 'first'],
        'rating_methods.0.line_name.column',
        'column-wrong-type',
    ],
    'column without a table'       => [
        'rating_methods.1.line_name',
        ['column' => 'code'],
        'rating_methods.1.line_name.column',
        'column-needs-rate-structure',
    ],
    'per meter no maximum'         => [
        'rating_methods.1.per_meter.maximum_distance',
        '__remove__',
        'rating_methods.1.per_meter.maximum_distance',
        'missing-field',
    ],
    'per meter maximum too far'    => [
        'rating_methods.1.per_meter.maximum_distance',
        20001,
        'rating_methods.1.per_meter.maximum_distance',
        'number-too-large',
    ],
    'minimum above maximum dist'   => [
        'rating_methods.1.per_meter.minimum_distance',
        2000,
        'rating_methods.1.per_meter.minimum_distance',
        'minimum-above-maximum',
    ],
    'rounding'                     => [
        'rating_methods.1.per_meter.rounding',
        'down',
        'rating_methods.1.per_meter.rounding',
        'not-one-of',
    ],
    'number with exponent'         => [
        'rating_methods.1.per_meter.minimum_distance',
        '1e1',
        'rating_methods.1.per_meter.minimum_distance',
        'wrong-type',
    ],
    'number with 7 decimals'       => [
        'rating_methods.1.per_meter.minimum_distance',
        '0.0000001',
        'rating_methods.1.per_meter.minimum_distance',
        'wrong-type',
    ],
    'duplicate service rate'       => ['rating_methods.1.key', 'tiered', 'rating_methods.1.key', 'duplicate'],
    'money as a float'             => [
        'rating_methods.1.per_meter.rate',
        2.1,
        'rating_methods.1.per_meter.rate',
        'wrong-type',
    ],
    'money too large'              => [
        'rating_methods.1.per_meter.rate',
        100000001,
        'rating_methods.1.per_meter.rate',
        'out-of-range',
    ],
    // Fees.
    'unknown fee kind'             => ['fees.0.kind', 'discount', 'fees.0.kind', 'not-one-of'],
    'charge for the kind'          => ['fees.2.charge', 'per_unit', 'fees.2.charge', 'not-one-of'],
    'no applies to'                => ['fees.0.applies_to', [], 'fees.0.applies_to', 'too-few'],
    'unknown applies to'           => ['fees.0.applies_to', ['NOPE'], 'fees.0.applies_to.0', 'unknown-product'],
    'own product'                  => ['fees.2.applies_to', ['PEAK'], 'fees.2.applies_to.0', 'own-product'],
    'later product'                => ['fees.0.applies_to', ['PARCEL'], 'fees.0.applies_to.0', 'later-product'],
    'subtotal product in a fee'    => ['fees.0.applies_to', ['PERCENT'], 'fees.0.applies_to.0', 'later-product'],
    'if missing value'             => ['fees.0.if_missing', 'ignore', 'fees.0.if_missing', 'not-one-of'],
    'bad date'                     => ['fees.0.effective_from', '2027-13-01', 'fees.0.effective_from', 'wrong-type'],
    'unknown attribute'            => ['fees.0.attribute', 'nope', 'fees.0.attribute', 'unknown-reference'],
    'equals on a boolean'          => ['fees.0.equals', 'yes', 'fees.0.equals', 'equals-not-allowed'],
    'per unit on a boolean'        => ['fees.0.charge', 'per_unit', 'fees.0.charge', 'per-unit-needs-number'],
    'amount on a parcel fee'       => ['fees.1.amount', 100, 'fees.1.amount', 'unknown-field'],
    'parcel if_missing'            => ['fees.1.if_missing', 'later', 'fees.1.if_missing', 'not-one-of'],
    'parcel entity per order'      => ['fees.1.charge', 'per_order', 'fees.1.charge', 'not-one-of'],
    'thresholds not increasing'    => [
        'fees.1.thresholds',
        [['over' => 30, 'amount' => 1], ['over' => 30, 'amount' => 2]],
        'fees.1.thresholds.1.over',
        'not-increasing',
    ],
    'too many thresholds'          => [
        'fees.1.thresholds',
        array_map(static fn ($n) => ['over' => $n, 'amount' => 1], range(1, 11)),
        'fees.1.thresholds',
        'too-many',
    ],
    'divisor on actual'            => ['fees.1.divisor', 5000, 'fees.1.divisor', 'divisor-not-allowed'],
    'dimensional without divisor'  => ['fees.1.measure', 'dimensional', 'fees.1.divisor', 'missing-field'],
    'weight unit for volume'       => ['fees.1.basis', 'volume', 'fees.1.unit', 'not-one-of'],
    'peak with nothing set'        => ['fees.2.weekdays', null, 'fees.2', 'needs-one-of'],
    'weekday out of range'         => ['fees.2.weekdays', [8], 'fees.2.weekdays.0', 'out-of-range'],
    'no weekdays'                  => ['fees.2.weekdays', [], 'fees.2.weekdays', 'too-few'],
    'window from equals to'        => [
        'fees.2.window',
        ['from' => '09:00', 'to' => '09:00'],
        'fees.2.window.to',
        'window-empty',
    ],
    'bad time'                     => [
        'fees.2.window',
        ['from' => '24:00', 'to' => '09:00'],
        'fees.2.window.from',
        'wrong-type',
    ],
    'unknown holiday list'         => ['fees.2.holidays', 'nope', 'fees.2.holidays', 'unknown-reference'],
    'duplicate fee key'            => ['fees.1.key', 'extra_handling', 'fees.1.key', 'duplicate'],
    // Subtotal fees.
    'percentage per line'          => ['subtotal_fees.0.charge', 'per_line', 'subtotal_fees.0.charge', 'not-one-of'],
    'amount on percentage'         => ['subtotal_fees.0.amount', 100, 'subtotal_fees.0.amount', 'not-allowed-for-mode'],
    'percentage on flat'           => [
        'subtotal_fees.1.percentage',
        100,
        'subtotal_fees.1.percentage',
        'not-allowed-for-mode',
    ],
    'percentage too large'         => [
        'subtotal_fees.0.percentage',
        100001,
        'subtotal_fees.0.percentage',
        'out-of-range',
    ],
    'product in two lists'         => [
        'subtotal_fees.2.skipped_for',
        ['ADDITIONAL'],
        'subtotal_fees.2.skipped_for.0',
        'product-in-two-lists',
    ],
    'requires a later product'     => [
        'subtotal_fees.1.requires',
        ['FLAT_B'],
        'subtotal_fees.1.requires.0',
        'later-product',
    ],
    'skips its own product'        => [
        'subtotal_fees.1.skipped_for',
        ['FLAT_A'],
        'subtotal_fees.1.skipped_for.0',
        'own-product',
    ],
    // Manual charges.
    'both amount and entered'      => [
        'manual_charges.0.entered',
        ['minimum' => 1, 'maximum' => 2],
        'manual_charges.0',
        'needs-exactly-one',
    ],
    'neither amount nor entered'   => ['manual_charges.0.amount', null, 'manual_charges.0', 'needs-exactly-one'],
    'entered with a quantity'      => [
        'manual_charges.1.quantity',
        ['unit' => 'h', 'step' => '1', 'maximum' => '2'],
        'manual_charges.1.quantity',
        'entered-takes-no-quantity',
    ],
    'entered minimum above max'    => [
        'manual_charges.1.entered',
        ['minimum' => 500, 'maximum' => 100],
        'manual_charges.1.entered.minimum',
        'minimum-above-maximum',
    ],
    'entered without maximum'      => [
        'manual_charges.1.entered',
        ['minimum' => 500],
        'manual_charges.1.entered.maximum',
        'missing-field',
    ],
    'step of zero'                 => [
        'manual_charges.0.quantity.step',
        '0',
        'manual_charges.0.quantity.step',
        'number-not-above',
    ],
    'maximum not a step multiple'  => [
        'manual_charges.0.quantity.maximum',
        '1.1',
        'manual_charges.0.quantity.maximum',
        'not-a-step',
    ],
    // Holiday lists.
    'holiday list bad date'        => [
        'holiday_lists',
        ['main' => ['2027-02-30']],
        'holiday_lists.main.0',
        'wrong-type',
    ],
    'holiday list bad name'        => ['holiday_lists', ['Main' => []], 'holiday_lists.Main', 'wrong-type'],
]);

test('values that must agree with each other', function (array $values, string $problemPath, string $key) {
    $profile = Profiles::example();
    foreach ($values as $path => $value) {
        $profile = Profiles::set($profile, $path, $value);
    }

    $problems = (new ProfileValidator())->check($profile);

    expect(array_map(static fn ($problem) => [$problem->path, $problem->key], $problems))
        ->toContain([$problemPath, 'extended-service-rates.profile.' . $key]);
})->with([
    'minimum above maximum'     => [
        ['fees.0.minimum' => 2000, 'fees.0.maximum' => 1000],
        'fees.0.minimum',
        'minimum-above-maximum',
    ],
    'until before from'         => [
        ['fees.0.effective_from' => '2027-05-01', 'fees.0.effective_until' => '2027-04-30'],
        'fees.0.effective_until',
        'until-before-from',
    ],
    'parcel order per entity'   => [
        ['fees.1.scope' => 'order', 'fees.1.charge' => 'per_entity'],
        'fees.1.charge',
        'not-one-of',
    ],
    'choice fee without equals' => [
        ['attributes.0' => [
            'key'     => 'extra',
            'name'    => 'Size',
            'scope'   => 'order',
            'type'    => 'choice',
            'choices' => [['key' => 's', 'name' => 'Small']],
        ]],
        'fees.0.equals',
        'missing-field',
    ],
    'choice fee unknown equals' => [
        [
            'attributes.0' => [
                'key'     => 'extra',
                'name'    => 'Size',
                'scope'   => 'order',
                'type'    => 'choice',
                'choices' => [['key' => 's', 'name' => 'Small']],
            ],
            'fees.0.equals' => 'l',
        ],
        'fees.0.equals',
        'unknown-reference',
    ],
    'duplicate applies to'    => [['fees.0.applies_to' => ['TIERED', 'TIERED']], 'fees.0.applies_to.1', 'duplicate'],
    'volume with a measure'   => [
        ['fees.1.basis' => 'volume', 'fees.1.unit' => 'm3'],
        'fees.1.measure',
        'measure-not-allowed',
    ],
]);

test('a profile above 64 KB is refused', function () {
    $profile = Profiles::set(
        Profiles::example(),
        'holiday_lists',
        array_fill_keys(array_map(static fn ($n) => "l$n", range(1, 10)), array_fill(0, 400, '2027-01-01')),
    );
    $profile = Profiles::set(
        $profile,
        'products',
        array_map(static fn ($n) => ['code' => "P$n", 'name' => str_repeat('n', 255)], range(1, 50)),
    );

    $keys = array_map(static fn ($problem) => $problem->key, (new ProfileValidator())->check($profile));

    expect($keys)->toContain('extended-service-rates.profile.too-large');
});

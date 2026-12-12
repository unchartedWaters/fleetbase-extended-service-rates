<?php

use Fleetbase\ExtendedServiceRates\Profile\OverrideValidator;
use Fleetbase\ExtendedServiceRates\Rating\RatingFailed;
use Fleetbase\ExtendedServiceRates\Tests\Support\Orders;
use Fleetbase\ExtendedServiceRates\Tests\Support\Profiles;

// A customer's overrides: which paths exist, their types, and the profile they make still
// passing every check.

test('valid overrides have no problems', function () {
    $problems = (new OverrideValidator())->check(Profiles::example(), [
        'rating_methods.distance.per_meter.rate'       => 160,
        'rating_methods.tiered.enabled'                => false,
        'rating_methods.tiered.minimum'                => 1000,
        'rating_methods.tiered.tiers'                  => [['up_to' => null, 'price' => ['value' => 2000]]],
        'fees.heavy.thresholds'                       => [['over' => 30, 'amount' => 50]],
        'fees.peak.weekdays'                          => [7],
        'fees.peak.window'                            => ['from' => '22:00', 'to' => '05:00'],
        'fees.extra_handling.amount'                  => null,
        'fees.extra_handling.if_missing'              => 'skip',
        'subtotal_fees.percent.percentage'            => 900,
        'subtotal_fees.flat_a.skipped_for'            => [],
        'manual_charges.hourly.offered'               => false,
        'manual_charges.hourly.quantity'              => ['unit' => 'h', 'step' => '0.5', 'maximum' => '12'],
        'manual_charges.entered.entered'              => ['minimum' => 500, 'maximum' => 9000],
        'allowed_rating_methods'                       => ['distance'],
    ]);

    expect($problems)->toBe([]);
});

test('an override that the profile cannot take is refused', function (string $path, mixed $value, string $key) {
    $problems = (new OverrideValidator())->check(Profiles::example(), [$path => $value]);

    expect(array_map(static fn ($problem) => [$problem->path, $problem->key], $problems))->toContain([$path, $key]);
})->with([
    'an unknown rule'                  => ['fees.nope.amount', 100, 'extended-service-rates.profile.unknown-reference'],
    'a structure field'                => [
        'fees.heavy.kind',
        'additional',
        'extended-service-rates.profile.unknown-override',
    ],
    'a charge mode'                    => [
        'subtotal_fees.percent.mode',
        'flat',
        'extended-service-rates.profile.unknown-override',
    ],
    'how a fee is charged'             => [
        'fees.peak.charge',
        'per_entity',
        'extended-service-rates.profile.unknown-override',
    ],
    'rule dates'                       => [
        'fees.peak.effective_from',
        '2027-01-01',
        'extended-service-rates.profile.unknown-override',
    ],
    'the maximum distance'             => [
        'rating_methods.distance.per_meter.maximum_distance',
        5000,
        'extended-service-rates.profile.unknown-override',
    ],
    'a per-meter field on tiers'       => [
        'rating_methods.tiered.per_meter.rate',
        100,
        'extended-service-rates.profile.unknown-override',
    ],
    'a field of another fee kind'      => ['fees.peak.thresholds', [], 'extended-service-rates.profile.unknown-override'],
    'an unknown holiday list'          => ['holiday_lists.nope', [], 'extended-service-rates.profile.unknown-override'],
    'money of the wrong type'          => [
        'fees.extra_handling.amount',
        '16.00',
        'extended-service-rates.profile.wrong-type',
    ],
    'negative money'                   => ['fees.extra_handling.amount', -1, 'extended-service-rates.profile.out-of-range'],
    'a percentage as a fraction'       => [
        'subtotal_fees.percent.percentage',
        0.11,
        'extended-service-rates.profile.wrong-type',
    ],
    'an unknown service rate'          => [
        'allowed_rating_methods',
        ['nope'],
        'extended-service-rates.profile.unknown-reference',
    ],
]);

test('an override that breaks the rule order checks is refused', function (string $path, mixed $value, string $key) {
    $problems = (new OverrideValidator())->check(Profiles::example(), [$path => $value]);

    expect(array_map(static fn ($problem) => $problem->key, $problems))->toContain($key)
        ->and(array_map(static fn ($problem) => $problem->path, $problems))->toContain($path);
})->with([
    'a later rule product'    => [
        'subtotal_fees.flat_a.applies_to',
        ['FLAT_B'],
        'extended-service-rates.profile.later-product',
    ],
    'its own product'         => ['fees.peak.applies_to', ['PEAK'], 'extended-service-rates.profile.own-product'],
    'a product in two lists'  => [
        'subtotal_fees.flat_b.skipped_for',
        ['ADDITIONAL'],
        'extended-service-rates.profile.product-in-two-lists',
    ],
    'an unknown product'      => ['fees.peak.applies_to', ['NOPE'], 'extended-service-rates.profile.unknown-product'],
    'minimum above maximum'   => [
        'rating_methods.distance.per_meter.minimum_distance',
        2000,
        'extended-service-rates.profile.minimum-above-maximum',
    ],
]);

test('an override cannot change how a manual charge works', function (string $path, mixed $value) {
    $problems = (new OverrideValidator())->check(Profiles::example(), [$path => $value]);

    expect(array_map(static fn ($problem) => [$problem->path, $problem->key], $problems))
        ->toContain([$path, 'extended-service-rates.profile.changes-charge-mode']);
})->with([
    'an amount on an entered charge'   => ['manual_charges.entered.amount', 100],
    'a flat charge made entered'       => ['manual_charges.hourly.entered', ['minimum' => 100, 'maximum' => 900]],
    'an entered charge made flat'      => ['manual_charges.entered.entered', null],
    'a per-hour charge made flat'      => ['manual_charges.hourly.quantity', null],
    'a quantity on an entered charge'  => [
        'manual_charges.entered.quantity',
        ['unit' => 'h', 'step' => '1', 'maximum' => '5'],
    ],
]);

test('a dated change cannot change how a manual charge works', function () {
    Orders::price([
        'changes' => [['path' => 'manual_charges.hourly.amount', 'value' => null, 'effective_from' => '2027-01-01']],
    ]);
})->throws(RatingFailed::class, 'extended-service-rates.rating.changes-invalid');

test('minimum above maximum is caught across two overrides', function () {
    $problems = (new OverrideValidator())->check(Profiles::example(), [
        'fees.peak.minimum' => 900,
        'fees.peak.maximum' => 800,
    ]);

    expect(array_map(static fn ($problem) => $problem->key, $problems))
        ->toContain('extended-service-rates.profile.minimum-above-maximum');
});

test('more than 200 overrides are refused', function () {
    $overrides = [];
    for ($index = 0; $index < 201; $index++) {
        $overrides["fees.nope$index.amount"] = 1;
    }

    $problems = (new OverrideValidator())->check(Profiles::example(), $overrides);

    expect($problems[0]->key)->toBe('extended-service-rates.profile.too-many');
});

test('rating refuses overrides that do not fit the profile', function () {
    Orders::price(['overrides' => ['fees.nope.amount' => 100]]);
})->throws(RatingFailed::class, 'extended-service-rates.rating.overrides-invalid');

test('a tier list override replaces the whole list', function () {
    $profile = Profiles::set(Profiles::example(), 'subtotal_fees.0.enabled', false);

    $quote = Orders::price([
        'profile'   => $profile,
        'overrides' => ['rating_methods.tiered.tiers' => [['up_to' => null, 'price' => ['value' => 2000]]]],
        'entities'  => array_fill(0, 3, Orders::entity(5)),
    ]);

    expect(Orders::lines($quote))->toBe([['TIERED', 'Tiered delivery', 3, 2000, 6000]]);
});

test('a holiday list override', function () {
    $profile = Profiles::set(Profiles::example(), 'subtotal_fees.0.enabled', false);
    $profile = Profiles::set($profile, 'holiday_lists', ['main' => []]);
    $profile = Profiles::set($profile, 'fees.2.weekdays', null);
    $profile = Profiles::set($profile, 'fees.2.holidays', 'main');

    $quote = Orders::price(['profile' => $profile, 'overrides' => ['holiday_lists.main' => ['2027-03-03']]]);

    expect($quote->total())->toBe(2700 + 2200);
});

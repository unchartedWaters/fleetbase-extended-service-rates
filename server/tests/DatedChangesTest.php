<?php

use Fleetbase\ExtendedServiceRates\Profile\ChangeValidator;
use Fleetbase\ExtendedServiceRates\Profile\ProfileValidator;
use Fleetbase\ExtendedServiceRates\Rating\RatingFailed;
use Fleetbase\ExtendedServiceRates\Tests\Support\Orders;
use Fleetbase\ExtendedServiceRates\Tests\Support\Profiles;

// Dated changes to global values: which values can change, which change is in effect on a date,
// and how they meet a customer's overrides.

test('money, percent and number values can change by date', function () {
    $problems = (new ChangeValidator())->check(Profiles::example(), [
        ['path' => 'subtotal_fees.percent.percentage', 'value' => 1300, 'effective_from' => '2027-04-01'],
        ['path' => 'fees.extra_handling.amount', 'value' => 1700, 'effective_from' => '2027-04-01'],
        [
            'path'           => 'fees.heavy.thresholds',
            'value'          => [['over' => 30, 'amount' => 45]],
            'effective_from' => '2027-04-01',
        ],
        ['path' => 'rating_methods.distance.per_meter.rate', 'value' => 220, 'effective_from' => '2027-04-01'],
        [
            'path'           => 'rating_methods.distance.per_meter.minimum_distance',
            'value'          => '12.5',
            'effective_from' => '2027-04-01',
        ],
        [
            'path'           => 'rating_methods.tiered.tiers',
            'value'          => [['up_to' => null, 'price' => ['value' => 2000]]],
            'effective_from' => '2027-04-01',
        ],
        ['path' => 'manual_charges.hourly.amount', 'value' => 4500, 'effective_from' => '2027-04-01'],
    ]);

    expect($problems)->toBe([]);
});

test('other values cannot change by date', function (array $change, string $key) {
    $problems = (new ChangeValidator())->check(Profiles::example(), [$change]);

    expect($problems[0]->key)->toBe($key)->and($problems[0]->path)->toStartWith('0');
})->with([
    'a switch'        => [
        ['path' => 'fees.peak.enabled', 'value' => false, 'effective_from' => '2027-04-01'],
        'extended-service-rates.profile.not-dated',
    ],
    'a product list'  => [
        ['path' => 'fees.peak.applies_to', 'value' => ['TIERED'], 'effective_from' => '2027-04-01'],
        'extended-service-rates.profile.not-dated',
    ],
    'the rounding'    => [
        ['path' => 'rating_methods.distance.per_meter.rounding', 'value' => 'none', 'effective_from' => '2027-04-01'],
        'extended-service-rates.profile.not-dated',
    ],
    'allowed rates'   => [
        ['path' => 'allowed_rating_methods', 'value' => [], 'effective_from' => '2027-04-01'],
        'extended-service-rates.profile.not-dated',
    ],
    'an unknown path' => [
        ['path' => 'fees.nope.amount', 'value' => 1, 'effective_from' => '2027-04-01'],
        'extended-service-rates.profile.unknown-reference',
    ],
    'a bad date'      => [
        ['path' => 'fees.peak.amount', 'value' => 1, 'effective_from' => '2027-02-30'],
        'extended-service-rates.profile.wrong-type',
    ],
    'a bad value'     => [
        ['path' => 'fees.peak.amount', 'value' => 'a lot', 'effective_from' => '2027-04-01'],
        'extended-service-rates.profile.wrong-type',
    ],
    'a missing field' => [['path' => 'fees.peak.amount', 'value' => 1], 'extended-service-rates.profile.missing-field'],
]);

test('the latest change on or before the rating date wins', function (string $pickup, int $total) {
    $profile = Profiles::set(Profiles::example(), 'fees.2.weekdays', [3]);
    foreach ([0, 1, 2] as $index) {
        $profile = Profiles::set($profile, "subtotal_fees.$index.enabled", false);
    }

    $quote = Orders::price(['profile' => $profile, 'pickup' => $pickup, 'changes' => [
        ['path' => 'fees.peak.amount', 'value' => 3000, 'effective_from' => '2027-05-05'],
        ['path' => 'fees.peak.amount', 'value' => 2500, 'effective_from' => '2027-04-07'],
    ]]);

    expect($quote->total())->toBe($total);
})->with([
    'before both'  => ['2027-03-31 10:00', 2700 + 2200],
    'after one'    => ['2027-04-07 10:00', 2700 + 2500],
    'after both'   => ['2027-05-05 10:00', 2700 + 3000],
]);

test('a change takes effect at 00:00 in the pickup timezone', function (string $utc, int $total) {
    $quote = Orders::price([
        'pickup_utc' => $utc,
        'timezone'   => 'America/Edmonton',
        'changes'    => [[
            'path'           => 'subtotal_fees.percent.percentage',
            'value'          => 1300,
            'effective_from' => '2027-04-01',
        ]],
    ]);

    expect($quote->total())->toBe($total);
})->with([
    '23:30 on March 31 in Edmonton, April 1 in UTC' => ['2027-04-01 05:30', 2997],
    '00:30 on April 1 in Edmonton'                  => ['2027-04-01 06:30', 3051],
]);

test('a change and an override that together break a check stop rating', function () {
    Orders::price([
        'overrides' => ['subtotal_fees.percent.minimum' => 800],
        'changes'   => [['path' => 'subtotal_fees.percent.maximum', 'value' => 500, 'effective_from' => '2027-01-01']],
    ]);
})->throws(RatingFailed::class, 'extended-service-rates.rating.profile-invalid-for-order');

test('rating refuses changes that do not fit the profile', function () {
    Orders::price(['changes' => [['path' => 'fees.peak.enabled', 'value' => false, 'effective_from' => '2027-01-01']]]);
})->throws(RatingFailed::class, 'extended-service-rates.rating.changes-invalid');

test('the quote records the values that came from overrides and changes', function () {
    $quote = Orders::price([
        'pickup'    => '2027-04-02 10:00',
        'overrides' => ['fees.extra_handling.amount' => 1000],
        'changes'   => [
            ['path' => 'subtotal_fees.percent.percentage', 'value' => 1300, 'effective_from' => '2027-04-01'],
            ['path' => 'subtotal_fees.percent.percentage', 'value' => 1500, 'effective_from' => '2027-06-01'],
        ],
    ]);

    expect($quote->meta)->toMatchArray([
        'timezone'     => 'UTC',
        'rating_date'  => '2027-04-02',
        'service_rate' => 'tiered',
        'overrides'    => ['fees.extra_handling.amount' => 1000],
        'changes'      => ['subtotal_fees.percent.percentage' => '2027-04-01'],
    ]);
});

test('two changes to one value on the same date are refused', function () {
    $problems = (new ChangeValidator())->check(Profiles::example(), [
        ['path' => 'fees.peak.amount', 'value' => 2300, 'effective_from' => '2027-04-01'],
        ['path' => 'fees.peak.amount', 'value' => 2400, 'effective_from' => '2027-04-01'],
    ]);

    expect(array_map(static fn ($problem) => [$problem->path, $problem->key], $problems))
        ->toBe([['1.effective_from', 'extended-service-rates.profile.duplicate']]);
});

test('changes valid alone that break a check together are named at the date they do', function () {
    $profile = Profiles::set(Profiles::set(Profiles::example(), 'fees.1.minimum', 1000), 'fees.1.maximum', 5000);

    $problems = (new ChangeValidator())->check($profile, [
        ['path' => 'fees.heavy.minimum', 'value' => 4000, 'effective_from' => '2027-06-01'],
        ['path' => 'fees.heavy.maximum', 'value' => 3000, 'effective_from' => '2027-05-01'],
    ]);

    expect(array_map(static fn ($problem) => [$problem->path, $problem->key, $problem->params], $problems))
        ->toBe([[
            '0.effective_from',
            'extended-service-rates.profile.change-timeline-invalid',
            ['date' => '2027-06-01', 'path' => 'fees.heavy.minimum'],
        ]]);
});

test('a customer override beats a dated value in the resolved profile at each date', function () {
    $profile    = (new ProfileValidator())->normalize(
        Profiles::set(Profiles::set(Profiles::example(), 'fees.1.minimum', 1000), 'fees.1.maximum', 5000),
    );
    $changes    = [['path' => 'fees.heavy.minimum', 'value' => 4000, 'effective_from' => '2027-06-01']];
    $validator  = new ChangeValidator();

    expect($validator->timeline($profile, $changes))->toBe([])
        ->and(array_keys($validator->timeline($profile, $changes, ['fees.heavy.maximum' => 3000])))
        ->toBe(['2027-06-01'])
        ->and($validator->timeline($profile, $changes, ['fees.heavy.minimum' => 2000, 'fees.heavy.maximum' => 3000]))
        ->toBe([]);
});

<?php

use Fleetbase\ExtendedServiceRates\Orders\FleetOpsOrderSource;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\FleetOpsDoubles;
use Illuminate\Database\Capsule\Manager as Capsule;

// Reading a Fleet-Ops order, its payload's entities and its customer into a RatingSubject.

beforeEach(function () {
    Database::fresh();
    Database::seed();
    FleetOpsDoubles::tables();
});

test('an order becomes a subject with its entities and inputs', function () {
    $meta = ['extended_service_rates' => ['service_rate' => 'tiered', 'row' => 'R1', 'attributes' => ['fragile' => true]]];
    FleetOpsDoubles::order(
        'a',
        ['distance' => 12000, 'scheduled_at' => '2027-03-03 10:00:00', 'created_at' => '2027-03-01 09:00:00', 'meta' => json_encode($meta)],
        [
            ['type' => 'box', 'weight' => '5', 'weight_unit' => 'kg', 'length' => '1', 'width' => '2', 'height' => '3', 'dimensions_unit' => 'cm', 'meta' => json_encode(['x' => 1])],
            ['type' => 'gone', 'deleted_at' => '2027-01-01 00:00:00'],
        ],
    );
    Capsule::table('entities')->insert(['payload_uuid' => 'payload-b', 'company_uuid' => Database::company('b'), 'type' => 'other company']);

    $subject = (new FleetOpsOrderSource())->subject(Database::company('a'), Database::order('a'));

    expect($subject->company)->toBe(Database::company('a'))
        ->and($subject->orderUuid)->toBe(Database::order('a'))
        ->and($subject->customerUuid)->toBe(Database::customer('a'))
        ->and($subject->customerIsContact)->toBeTrue()
        ->and($subject->distanceMeters)->toBe(12000)
        ->and($subject->scheduledAt)->toBe('2027-03-03 10:00:00')
        ->and($subject->createdAt)->toBe('2027-03-01 09:00:00')
        ->and($subject->alreadyPurchased)->toBeFalse()
        ->and($subject->inputs)->toBe($meta['extended_service_rates'])
        ->and($subject->entities)->toBe([[
            'type'   => 'box', 'weight' => '5', 'weight_unit' => 'kg', 'length' => '1', 'width' => '2',
            'height' => '3', 'dimensions_unit' => 'cm', 'attributes' => ['x' => 1],
        ]]);
});

test('a purchase rate on the order means it is already purchased; another customer type is not a contact', function () {
    FleetOpsDoubles::order('a', ['purchase_rate_uuid' => 'rate-1', 'customer_type' => 'Fleetbase\\FleetOps\\Models\\Vendor']);

    $subject = (new FleetOpsOrderSource())->subject(Database::company('a'), Database::order('a'));

    expect($subject->alreadyPurchased)->toBeTrue()
        ->and($subject->customerIsContact)->toBeFalse()
        ->and($subject->inputs)->toBe([])
        ->and($subject->entities)->toBe([]);
});

test('a contact stored with a leading backslash, as Fleet-Ops 0.9 does, is a contact', function () {
    FleetOpsDoubles::order('a', ['customer_type' => '\\Fleetbase\\FleetOps\\Models\\Contact']);

    $subject = (new FleetOpsOrderSource())->subject(Database::company('a'), Database::order('a'));

    expect($subject->customerIsContact)->toBeTrue();
});

test('another company\'s, deleted and unknown orders give null', function () {
    $source = new FleetOpsOrderSource();
    FleetOpsDoubles::order('a', ['deleted_at' => '2027-01-01 00:00:00']);

    expect($source->subject(Database::company('a'), Database::order('b')))->toBeNull()
        ->and($source->subject(Database::company('a'), Database::order('a')))->toBeNull()
        ->and($source->subject(Database::company('a'), 'nope'))->toBeNull();
});

test('entities whose company_uuid Fleet-Ops left empty are still priced', function () {
    FleetOpsDoubles::order('a', ['distance' => 1000], [['type' => 'box', 'weight' => '5', 'weight_unit' => 'kg']]);
    Capsule::table('entities')->update(['company_uuid' => null]);

    $subject = (new FleetOpsOrderSource())->subject(Database::company('a'), Database::order('a'));

    expect($subject->entities)->toHaveCount(1);
});

test('a distance of 0 or less is unknown, a positive one is kept', function (mixed $stored, ?int $expected) {
    FleetOpsDoubles::order('a', ['distance' => $stored]);

    $subject = (new FleetOpsOrderSource())->subject(Database::company('a'), Database::order('a'));

    expect($subject->distanceMeters)->toBe($expected);
})->with([
    'zero'           => [0, null],
    'zero as string' => ['0', null],
    'negative'       => [-5, null],
    'null'           => [null, null],
    'positive'       => [1500, 1500],
    'string'         => ['1500', 1500],
]);

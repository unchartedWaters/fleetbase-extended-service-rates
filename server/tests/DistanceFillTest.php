<?php

use Fleetbase\ExtendedServiceRates\Orders\DistanceRefresh;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\FleetOpsDoubles;
use Illuminate\Database\Capsule\Manager as Capsule;

// The customer API leaves an order without a distance. It is filled from pickup to dropoff, never
// from where a driver is now, which by collect time can be anywhere.

final class DistanceMatrixDouble
{
    /** @var list<array{0: mixed, 1: mixed}> */
    public static array $asked = [];

    public static function getDrivingDistanceAndTime(mixed $from, mixed $to, array $options = []): object
    {
        self::$asked[] = [$from, $to];

        return (object) ['distance' => 4200.4, 'time' => 60.0];
    }
}

beforeEach(function () {
    Database::fresh();
    Database::seed();
    FleetOpsDoubles::tables();
    FleetOpsDoubles::order('a');
    DistanceMatrixDouble::$asked   = [];
    FleetOpsDoubles::ORDER::$stops = (object) ['pickup' => (object) ['location' => 'A'], 'dropoff' => (object) ['location' => 'B']];
    $this->fill                    = fn () => (new DistanceRefresh(FleetOpsDoubles::ORDER, DistanceMatrixDouble::class))->fillMissing(Database::company('a'), Database::order('a'));
    $this->distance                = fn () => Capsule::table('orders')->where('uuid', Database::order('a'))->value('distance');
});

test('a missing distance is filled from pickup to dropoff', function () {
    ($this->fill)();

    expect(DistanceMatrixDouble::$asked)->toBe([['A', 'B']])->and((int) ($this->distance)())->toBe(4200);
});

test('a stored distance is kept', function () {
    Capsule::table('orders')->where('uuid', Database::order('a'))->update(['distance' => 100]);

    ($this->fill)();

    expect(DistanceMatrixDouble::$asked)->toBe([])->and((int) ($this->distance)())->toBe(100);
});

test('an order without both ends is left without one', function () {
    FleetOpsDoubles::ORDER::$stops = (object) ['pickup' => null, 'dropoff' => (object) ['location' => 'B']];

    ($this->fill)();

    expect(($this->distance)())->toBeNull();
});

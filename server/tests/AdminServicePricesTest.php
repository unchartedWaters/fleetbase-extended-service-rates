<?php

use Fleetbase\ExtendedServiceRates\Admin\ServicePrices;
use Fleetbase\ExtendedServiceRates\Orders\OrderPricer;
use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;
use Fleetbase\ExtendedServiceRates\Tests\Support\Subjects;

beforeEach(function () {
    Database::fresh();
    Database::seed();
});

// What a service adds to the order being filled in: the order priced with it and without it.

function pricesWith(array $attributes, array $keys, array $extra = []): array
{
    $pricer = new class($extra) implements QuotePricer {
        /** @param array<string, mixed> $extra */
        public function __construct(private readonly array $extra)
        {
        }

        public function price(RatingSubject $subject): array
        {
            $attributes = $subject->inputs['attributes'] ?? [];
            if (($this->extra['fail_with'] ?? null) !== null && ($attributes[$this->extra['fail_with']] ?? false) === true) {
                return ['status' => 'failed', 'key' => 'x', 'params' => []];
            }
            $total = 1000 + (($attributes['rush'] ?? false) === true ? 500 : 0) + (($attributes['sign'] ?? false) === true ? 200 : 0);

            return ['status' => 'priced', 'quote' => ['currency' => 'USD', 'total' => $total, 'lines' => []]];
        }
    };
    $subject = new RatingSubject('a', null, null, false, null, null, 5000, [], ['service_rate' => 'std', 'attributes' => $attributes]);

    return (new ServicePrices($pricer))->for($subject, $keys);
}

test('a service not yet ticked shows what ticking it would add', function () {
    expect(pricesWith([], ['rush', 'sign']))->toBe([
        'rush' => ['amount' => 500, 'currency' => 'USD'],
        'sign' => ['amount' => 200, 'currency' => 'USD'],
    ]);
});

test('a ticked service shows what it adds now, the same amount', function () {
    expect(pricesWith(['rush' => true], ['rush', 'sign']))->toBe([
        'rush' => ['amount' => 500, 'currency' => 'USD'],
        'sign' => ['amount' => 200, 'currency' => 'USD'],
    ]);
});

test('a service that adds nothing, or whose order cannot be priced, shows no price', function () {
    expect(pricesWith([], ['other']))->toBe(['other' => null])
        ->and(pricesWith([], ['rush', 'sign'], ['fail_with' => 'rush']))->toBe([
            'rush' => null,
            'sign' => ['amount' => 200, 'currency' => 'USD'],
        ]);
});

test('only the first ten services are priced', function () {
    $keys   = array_map(static fn (int $n): string => "s$n", range(1, 12));
    $prices = pricesWith([], $keys);

    expect(array_keys($prices))->toBe($keys)
        ->and($prices['s11'])->toBeNull()
        ->and($prices['s12'])->toBeNull();
});

test('with the real engine, a service adds what the order costs more with it', function () {
    Subjects::settings('a', Stores::profile('a')->uuid);
    $pricer = new OrderPricer(static fn () => new DateTimeImmutable(Stores::NOW));

    $prices = (new ServicePrices($pricer))->for(Subjects::subject(), ['extra']);

    // The fee is 1600; a percentage subtotal fee of the example profile also counts it (11%), which
    // is why the price comes from pricing the order and not from reading the fee.
    expect($prices)->toBe(['extra' => ['amount' => 1776, 'currency' => 'USD']]);
});

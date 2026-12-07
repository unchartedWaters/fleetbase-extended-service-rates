<?php

use Fleetbase\ExtendedServiceRates\Listeners\PriceOrderOnReady;
use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsOrderSource;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsQuoteSink;
use Fleetbase\ExtendedServiceRates\Orders\OrderSource;
use Fleetbase\ExtendedServiceRates\Orders\PriceOrder;
use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Orders\QuoteSink;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;
use Fleetbase\ExtendedServiceRates\Orders\Registration;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\FleetOpsDoubles;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Symfony\Component\Yaml\Yaml;

// Rating an order once when it is ready, never blocking it.

beforeEach(function () {
    Database::fresh();
    Database::seed();
    FleetOpsDoubles::tables();
    FleetOpsDoubles::order('a');
    FleetOpsDoubles::order('b');
    $this->company = Database::company('a');
    $this->order   = Database::order('a');
    $this->sink    = new FleetOpsQuoteSink(FleetOpsDoubles::QUOTE, FleetOpsDoubles::ITEM, FleetOpsDoubles::ORDER);
    $this->pricer  = FleetOpsDoubles::pricer(static fn () => FleetOpsDoubles::priced());
    $this->make    = fn () => new PriceOrder(new FleetOpsOrderSource(), $this->pricer, $this->sink, static fn () => new DateTimeImmutable('2026-12-01T10:00:00Z'));
});

test('a priced order gets one purchased quote and a priced row', function () {
    $row = ($this->make)()->handle($this->company, $this->order);

    expect($row->status)->toBe('priced')
        ->and($row->profile_key)->toBe('main')
        ->and($row->profile_version)->toBe(3)
        ->and($row->source)->toBe(['default' => true])
        ->and(Capsule::table('service_quotes')->count())->toBe(1)
        ->and($row->quote_uuid)->toBe(Capsule::table('service_quotes')->value('uuid'))
        ->and(Capsule::table('service_quotes')->value('expired_at'))->toBeNull()
        ->and(FleetOpsDoubles::ORDER::$purchases)->toHaveCount(1);
    $meta = json_decode((string) Capsule::table('service_quotes')->value('meta'), true)['extended_service_rates'];
    expect($meta['profile'])->toBe('main')
        ->and($meta['version'])->toBe(3)
        ->and($meta['source'])->toBe(['default' => true])
        ->and($meta)->toHaveKey('inputs');
});

test('the quote meta keeps the pricer lines, one for each item, in the items\' order', function () {
    $priced                     = FleetOpsDoubles::priced();
    $second                     = ['product' => 'q', 'billing_code' => 'FUEL', 'name' => 'Fuel', 'quantity' => 1, 'unit_amount' => 300, 'amount' => 300, 'sources' => []];
    $priced['quote']['lines'][] = $second;
    $priced['quote']['total'] += 300;
    $this->pricer = FleetOpsDoubles::pricer(static fn () => $priced);

    ($this->make)()->handle($this->company, $this->order);

    $lines = json_decode((string) Capsule::table('service_quotes')->value('meta'), true)['extended_service_rates']['lines'];
    $items = Capsule::table('service_quote_items')->get();
    expect($lines)->toBe($priced['quote']['lines'])->and($items)->toHaveCount(2);
    foreach ($lines as $i => $line) {
        expect($items[$i]->code)->toBe($line['billing_code'])->and($items[$i]->details)->toBe($line['name']);
    }
});

test('a second run for the same order changes nothing', function () {
    ($this->make)()->handle($this->company, $this->order);
    // the order now has its purchase rate: the first row still decides
    ($this->make)()->handle($this->company, $this->order);

    expect(Capsule::table('service_quotes')->count())->toBe(1)
        ->and(OrderRating::query()->count())->toBe(1)
        ->and($this->pricer->calls)->toBe(1)
        ->and(FleetOpsDoubles::ORDER::$purchases)->toHaveCount(1);
});

test('the row is written last: a purchase that throws leaves no row, quote or purchase, and a retry works', function () {
    FleetOpsDoubles::ORDER::$failPurchase = true;

    $row = ($this->make)()->handle($this->company, $this->order);

    expect($row->status)->toBe('failed')
        ->and($row->problem_key)->toBe('extended-service-rates.order.rating-error')
        ->and(Capsule::table('service_quotes')->count())->toBe(0)
        ->and(Capsule::table('service_quote_items')->count())->toBe(0)
        ->and(FleetOpsDoubles::ORDER::$purchases)->toBe([])
        ->and(OrderRating::query()->where('status', 'priced')->count())->toBe(0);

    FleetOpsDoubles::ORDER::$failPurchase = false;
    $retry                                = ($this->make)()->handle($this->company, $this->order);

    expect($retry->status)->toBe('priced')
        ->and(OrderRating::query()->count())->toBe(1)
        ->and(Capsule::table('service_quotes')->count())->toBe(1);
});

test('a priced row whose quote is gone is priced again', function () {
    $first = ($this->make)()->handle($this->company, $this->order);
    Capsule::table('service_quotes')->delete();
    Capsule::table('orders')->update(['purchase_rate_uuid' => null]);

    $second = ($this->make)()->handle($this->company, $this->order);

    expect($second->quote_uuid)->not->toBe($first->quote_uuid)
        ->and(OrderRating::query()->count())->toBe(1);
});

test('failed and skipped results are recorded, and can be retried', function () {
    $answers = [
        ['status' => 'failed', 'key' => 'extended-service-rates.rating.no-row', 'params' => ['row' => 'R9']],
        ['status' => 'skipped', 'reason' => 'no-profile'],
        FleetOpsDoubles::priced(),
    ];
    $this->pricer = FleetOpsDoubles::pricer(static function () use (&$answers) {
        return array_shift($answers);
    });

    $failed = ($this->make)()->handle($this->company, $this->order);
    expect($failed->status)->toBe('failed')
        ->and($failed->problem_key)->toBe('extended-service-rates.rating.no-row')
        ->and($failed->problem_params)->toBe(['row' => 'R9']);

    $skipped = ($this->make)()->handle($this->company, $this->order);
    expect($skipped->status)->toBe('skipped')
        ->and($skipped->problem_key)->toBe('no-profile')
        ->and($skipped->problem_params)->toBeNull();

    $priced = ($this->make)()->handle($this->company, $this->order);
    expect($priced->status)->toBe('priced')
        ->and($priced->problem_key)->toBeNull()
        ->and(OrderRating::query()->count())->toBe(1);
});

test('an order bought explicitly with a built-in rate is skipped without rating', function () {
    Capsule::table('orders')->update(['purchase_rate_uuid' => 'rate-1']);

    $row = ($this->make)()->handle($this->company, $this->order);

    expect($row->status)->toBe('skipped')
        ->and($row->problem_key)->toBe('already-purchased')
        ->and($this->pricer->calls)->toBe(0)
        ->and(Capsule::table('service_quotes')->count())->toBe(0);
});

test('an order bought in the order form from an extended quote is recorded as priced from that quote', function () {
    $priced = FleetOpsDoubles::priced();
    $meta   = ['profile' => 'main', 'version' => 3, 'source' => ['default' => true], 'lines' => $priced['quote']['lines']];
    $quote  = $this->sink->create($this->company, $priced['quote'], $meta, null);
    $this->sink->purchase($this->company, $this->order, $quote, []);
    Capsule::table('service_quotes')->update(['expired_at' => '2999-01-01 00:00:00']);

    $row = ($this->make)()->handle($this->company, $this->order);

    expect($row->status)->toBe('priced')
        ->and($row->quote_uuid)->toBe($quote)
        ->and($row->profile_key)->toBe('main')
        ->and($row->profile_version)->toBe(3)
        ->and($row->source)->toBe(['default' => true])
        ->and($this->pricer->calls)->toBe(0)
        ->and(Capsule::table('service_quotes')->value('expired_at'))->toBeNull()
        ->and(Capsule::table('service_quotes')->count())->toBe(1)
        ->and(FleetOpsDoubles::ORDER::$purchases)->toHaveCount(1);
});

test('an order bought with a built-in quote or another company\'s extended quote stays skipped', function (string $company, string $meta) {
    Capsule::table('service_quotes')->insert(['uuid' => 'q-x', 'company_uuid' => Database::company($company), 'meta' => $meta]);
    Capsule::table('purchase_rates')->insert(['uuid' => 'rate-1', 'company_uuid' => $this->company, 'service_quote_uuid' => 'q-x']);
    Capsule::table('orders')->update(['purchase_rate_uuid' => 'rate-1']);

    $row = ($this->make)()->handle($this->company, $this->order);

    expect($row->status)->toBe('skipped')->and($row->problem_key)->toBe('already-purchased');
})->with([
    'built-in'      => ['a', '{}'],
    'other company' => ['b', '{"extended_service_rates":{"profile":"main","version":3}}'],
]);

test('a missing order records nothing', function () {
    $row = ($this->make)()->handle($this->company, 'nope');

    expect($row)->toBeNull()
        ->and(OrderRating::query()->count())->toBe(0);
});

test('an item sum that is not the quote amount fails the order and buys nothing', function () {
    $this->pricer = FleetOpsDoubles::pricer(static function () {
        $priced                   = FleetOpsDoubles::priced();
        $priced['quote']['total'] = 1;

        return $priced;
    });

    $row = ($this->make)()->handle($this->company, $this->order);

    expect($row->status)->toBe('failed')
        ->and(Capsule::table('service_quotes')->count())->toBe(0);
});

test('the rating error has English text', function () {
    $all = Yaml::parseFile(__DIR__ . '/../../translations/en-us.yaml')['extended-service-rates'];

    expect($all['order']['rating-error'])->toBeString();
});

// The listener: the company comes from the order, the session is not used, nothing escapes.

function readyEvent(string $order): object
{
    return (object) ['modelUuid' => $order];
}

test('the listener prices the order with the company taken from the order', function () {
    $seen   = [];
    $pricer = FleetOpsDoubles::pricer(static function (RatingSubject $subject) use (&$seen) {
        $seen[] = $subject->company;

        return FleetOpsDoubles::priced();
    });
    $container = Container::getInstance();
    $container->instance(OrderSource::class, new FleetOpsOrderSource());
    $container->instance(QuotePricer::class, $pricer);
    $container->instance(QuoteSink::class, $this->sink);

    (new PriceOrderOnReady())->handle(readyEvent(Database::order('b')));

    expect($seen)->toBe([Database::company('b')])
        ->and(OrderRating::query()->where('company_uuid', Database::company('b'))->value('status'))->toBe('priced');
});

test('nothing escapes the listener', function () {
    // nothing is bound in the container: resolving PriceOrder throws
    Container::getInstance()->forgetInstance(OrderSource::class);
    $listener = new PriceOrderOnReady();

    $listener->handle(readyEvent(Database::order('a')));
    $listener->handle(readyEvent('unknown order'));
    $listener->handle((object) []);

    expect(OrderRating::query()->count())->toBe(0);
});

test('the listener is registered only when the OrderReady class exists', function () {
    $events = new Dispatcher();
    Registration::register($events);
    expect($events->hasListeners(Registration::EVENT))->toBeFalse();

    Registration::register($events, 'Fleetbase\\ExtendedServiceRates\\Tests\\Support\\SomeEvent');
    expect($events->hasListeners('Fleetbase\\ExtendedServiceRates\\Tests\\Support\\SomeEvent'))->toBeFalse();

    Registration::register($events, stdClass::class);
    expect($events->hasListeners(stdClass::class))->toBeTrue();
});

test('an order bought while it was being priced is skipped, with no quote kept and no second purchase', function () {
    $this->pricer = FleetOpsDoubles::pricer(static function () {
        Capsule::table('orders')->update(['purchase_rate_uuid' => 'rate-concurrent']);

        return FleetOpsDoubles::priced();
    });

    $row = ($this->make)()->handle($this->company, $this->order);

    expect($row->status)->toBe('skipped')
        ->and($row->problem_key)->toBe('already-purchased')
        ->and(Capsule::table('service_quotes')->count())->toBe(0)
        ->and(FleetOpsDoubles::ORDER::$purchases)->toBe([]);
});

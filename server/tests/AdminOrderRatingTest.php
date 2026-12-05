<?php

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\OrderRatings;
use Fleetbase\ExtendedServiceRates\Http\Controllers\Internal\v1\OrderRatingController;
use Fleetbase\ExtendedServiceRates\Models\OrderRating;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsOrderSource;
use Fleetbase\ExtendedServiceRates\Orders\FleetOpsQuoteSink;
use Fleetbase\ExtendedServiceRates\Orders\PriceOrder;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\FleetOpsDoubles;
use Fleetbase\ExtendedServiceRates\Tests\Support\Messages;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

// The console reads how an order was priced and retries it: one body for every status, only for
// the company's own orders, and a retry never prices an order that is already priced.

beforeEach(function () {
    Database::fresh();
    Database::seed();
    FleetOpsDoubles::tables();
    Schema::table('orders', static function (Blueprint $table): void {
        $table->string('public_id', 191)->nullable();
    });
    Capsule::table('orders')->where('uuid', Database::order('a'))->update(['public_id' => 'order_a']);
    FleetOpsDoubles::order('a');
    FleetOpsDoubles::order('b');
    $this->company = Database::company('a');
    $this->order   = Database::order('a');
    $this->pricer  = FleetOpsDoubles::pricer(static fn () => FleetOpsDoubles::priced());
    $this->sink    = new FleetOpsQuoteSink(FleetOpsDoubles::QUOTE, FleetOpsDoubles::ITEM, FleetOpsDoubles::ORDER);
    Container::setInstance(new Container());
    Container::getInstance()->instance(PriceOrder::class, new PriceOrder(new FleetOpsOrderSource(), $this->pricer, $this->sink));
});

function ratingRow(string $status, array $fields = []): void
{
    OrderRating::query()->create(array_merge(
        ['company_uuid' => Database::company('a'), 'order_uuid' => Database::order('a'), 'status' => $status],
        $fields,
    ));
}

function ratingRefusal(Closure $call): array
{
    try {
        $call();
    } catch (AdminRefused $refused) {
        return ['status' => $refused->status] + $refused->body;
    }

    throw new LogicException('not refused');
}

test('an order never priced is none', function () {
    expect((new OrderRatings($this->company))->show($this->order))->toBe([
        'order_uuid' => $this->order,
        'status'     => 'none',
        'quote'      => null,
        'problem'    => null,
        'profile'    => null,
        'source'     => null,
    ]);
});

test('a priced order shows its quote amount in minor units, its profile and its source', function () {
    Capsule::table('service_quotes')->insert(['uuid' => 'q1', 'company_uuid' => $this->company, 'amount' => '5400', 'currency' => 'USD']);
    Capsule::table('service_quote_items')->insert([
        ['uuid' => 'i2', 'service_quote_uuid' => 'q1', 'amount' => '900', 'currency' => 'USD', 'details' => 'Fuel surcharge', 'code' => 'FUEL', 'deleted_at' => null],
        ['uuid' => 'i1', 'service_quote_uuid' => 'q1', 'amount' => '4500', 'currency' => 'USD', 'details' => 'Route delivery', 'code' => 'ROUTE', 'deleted_at' => null],
        ['uuid' => 'i3', 'service_quote_uuid' => 'q-other', 'amount' => '1', 'currency' => 'USD', 'details' => 'Not this quote', 'code' => 'X', 'deleted_at' => null],
        ['uuid' => 'i4', 'service_quote_uuid' => 'q1', 'amount' => '7', 'currency' => 'USD', 'details' => 'Deleted', 'code' => 'D', 'deleted_at' => '2027-01-01 00:00:00'],
    ]);
    ratingRow('priced', ['quote_uuid' => 'q1', 'profile_key' => 'main', 'profile_version' => 3, 'source' => ['default' => true]]);

    $body = (new OrderRatings($this->company))->show($this->order);

    expect($body)->toBe([
        'order_uuid' => $this->order,
        'status'     => 'priced',
        'quote'      => [
            'uuid'     => 'q1',
            'amount'   => 5400,
            'currency' => 'USD',
            // in the order Fleet-Ops stored them, with amounts in minor units
            'lines'    => [
                ['name' => 'Fuel surcharge', 'code' => 'FUEL', 'amount' => 900],
                ['name' => 'Route delivery', 'code' => 'ROUTE', 'amount' => 4500],
            ],
        ],
        'problem'    => null,
        'profile'    => ['key' => 'main', 'version' => 3],
        'source'     => ['default' => true],
    ])->and($body['quote']['amount'])->toBeInt();
});

test('another company\'s quote is not shown', function () {
    Capsule::table('service_quotes')->insert(['uuid' => 'q1', 'company_uuid' => Database::company('b'), 'amount' => 1, 'currency' => 'USD']);
    ratingRow('priced', ['quote_uuid' => 'q1', 'profile_key' => 'main', 'profile_version' => 3]);

    expect((new OrderRatings($this->company))->show($this->order)['quote'])->toBeNull();
});

test('a quote with no lines shows an empty list', function () {
    Capsule::table('service_quotes')->insert(['uuid' => 'q1', 'company_uuid' => $this->company, 'amount' => '100', 'currency' => 'USD']);
    ratingRow('priced', ['quote_uuid' => 'q1', 'profile_key' => 'main', 'profile_version' => 3]);

    expect((new OrderRatings($this->company))->show($this->order)['quote']['lines'])->toBe([]);
});

test('a failed order shows the stored problem and its parameters', function () {
    ratingRow('failed', ['problem_key' => 'extended-service-rates.rating.too-many-lines', 'problem_params' => ['max' => 50]]);

    $body = (new OrderRatings($this->company))->show($this->order);

    expect($body['status'])->toBe('failed')
        ->and($body['problem'])->toBe(['key' => 'extended-service-rates.rating.too-many-lines', 'params' => ['max' => 50]])
        ->and($body['quote'])->toBeNull();
});

test('a failed order without parameters has none', function () {
    ratingRow('failed', ['problem_key' => 'extended-service-rates.order.rating-error']);

    expect((new OrderRatings($this->company))->show($this->order)['problem']['params'])->toBe([]);
});

test('a skipped order names its reason, and every reason has English text', function (string $reason) {
    ratingRow('skipped', ['problem_key' => $reason]);

    $body = (new OrderRatings($this->company))->show($this->order);

    expect($body['status'])->toBe('skipped')
        ->and($body['problem'])->toBe(['key' => 'extended-service-rates.order.skipped.' . $reason, 'params' => []])
        ->and(Messages::translations()['order']['skipped'][$reason] ?? null)->toBeString();
})->with(['disabled', 'no-profile', 'already-purchased', 'unsupported-customer']);

test('an order is found by its public id too', function () {
    expect((new OrderRatings($this->company))->show('order_a')['order_uuid'])->toBe($this->order);
});

test('another company\'s order, or none, is not found', function () {
    expect(ratingRefusal(fn () => (new OrderRatings(Database::company('b')))->show($this->order)))->toBe(['status' => 404, 'refused' => 'not-found'])
        ->and(ratingRefusal(fn () => (new OrderRatings(Database::company('b')))->show('order_a'))['status'])->toBe(404)
        ->and(ratingRefusal(fn () => (new OrderRatings($this->company))->retry('nope'))['status'])->toBe(404)
        ->and($this->pricer->calls)->toBe(0);
});

test('a retry prices the order once and shows the new status', function () {
    ratingRow('failed', ['problem_key' => 'extended-service-rates.order.rating-error']);

    $body = (new OrderRatings($this->company))->retry($this->order);

    expect($this->pricer->calls)->toBe(1)
        ->and($body['status'])->toBe('priced')
        ->and($body['quote']['amount'])->toBe(5400)
        ->and($body['profile'])->toBe(['key' => 'main', 'version' => 3])
        ->and($body['problem'])->toBeNull()
        ->and(OrderRating::query()->count())->toBe(1);
});

test('a retry of an order never priced prices it', function () {
    expect((new OrderRatings($this->company))->retry($this->order)['status'])->toBe('priced')
        ->and($this->pricer->calls)->toBe(1);
});

test('a retry that fails again shows the failure', function () {
    $this->pricer = FleetOpsDoubles::pricer(static fn () => ['status' => 'failed', 'key' => 'extended-service-rates.rating.too-many-lines', 'params' => ['max' => 50]]);
    Container::getInstance()->instance(PriceOrder::class, new PriceOrder(new FleetOpsOrderSource(), $this->pricer, $this->sink));

    $body = (new OrderRatings($this->company))->retry($this->order);

    expect($body['status'])->toBe('failed')->and($body['problem']['params'])->toBe(['max' => 50]);
});

test('a retry of a priced order is refused and prices nothing', function () {
    (new OrderRatings($this->company))->retry($this->order);

    $refusal = ratingRefusal(fn () => (new OrderRatings($this->company))->retry($this->order));

    expect($refusal['status'])->toBe(422)
        ->and($refusal['problems'][0]['key'])->toBe('extended-service-rates.admin.order-already-priced')
        ->and(Messages::translations()['admin']['order-already-priced'] ?? null)->toBeString()
        ->and($this->pricer->calls)->toBe(1);
});

test('with no company in the session the order is not found', function () {
    $session = new Store('t', new ArraySessionHandler(10));
    Container::getInstance()->instance('session', $session);
    Facade::setFacadeApplication(Container::getInstance());
    Facade::clearResolvedInstances();
    $controller = new class extends OrderRatingController {
        public function run(string $order): int
        {
            return $this->respond(fn () => (new OrderRatings($this->company()))->show($order))->getStatusCode();
        }
    };

    expect($controller->run($this->order))->toBe(404)->and($this->pricer->calls)->toBe(0);
});

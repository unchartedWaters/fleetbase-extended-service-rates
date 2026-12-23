<?php

use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Orders\QuoteSink;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;
use Fleetbase\ExtendedServiceRates\Quotes\AppendExtendedQuote;
use Fleetbase\ExtendedServiceRates\Quotes\Registration;
use Fleetbase\ExtendedServiceRates\Quotes\RequestReader;
use Fleetbase\ExtendedServiceRates\Quotes\ResponseMerger;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;
use Fleetbase\ExtendedServiceRates\Tests\Support\Subjects;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Psr\Log\AbstractLogger;

function quoteFakes(array $result): object
{
    return new class($result) {
        public ?RatingSubject $priced  = null;
        public array $created          = [];
        public array $logs             = [];
        public QuotePricer $pricer;
        public QuoteSink $sink;
        public AbstractLogger $log;

        public function __construct(public array $result)
        {
            $me           = $this;
            $this->pricer = new class($me) implements QuotePricer {
                public function __construct(private object $me)
                {
                }

                public function price(RatingSubject $subject): array
                {
                    $this->me->priced = $subject;

                    return $this->me->result;
                }
            };
            $this->sink = new class($me) implements QuoteSink {
                public function __construct(private object $me)
                {
                }

                public function create(string $company, array $quote, array $meta, ?DateTimeImmutable $expiresAt): string
                {
                    $this->me->created[] = [$company, $quote, $meta, $expiresAt];

                    return 'q-1';
                }

                public function purchase(string $company, string $orderUuid, string $quoteUuid, array $meta): void
                {
                }

                public function adoptBoughtQuote(string $company, string $orderUuid): ?array
                {
                    return null;
                }

                public function paidAtCheckout(string $company, string $orderUuid): bool
                {
                    return false;
                }

                public function exists(string $company, string $quoteUuid): bool
                {
                    return true;
                }

                public function render(string $company, string $quoteUuid): array
                {
                    return ['uuid'          => $quoteUuid, 'public_id' => 'quote_x', 'request_id' => 'request_x', 'amount' => 1500, 'currency' => 'CAD',
                        'service_rate_name' => 'Extended Service Rates', 'service_name' => 'Extended Service Rates', 'items' => [['details' => 'Base', 'amount' => 1500, 'code' => 'base']], 'meta' => ['extended_service_rates' => []]];
                }
            };
            $this->log = new class($me) extends AbstractLogger {
                public function __construct(private object $me)
                {
                }

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    $this->me->logs[] = [$level, (string) $message];
                }
            };
        }

        public function middleware(): AppendExtendedQuote
        {
            return new AppendExtendedQuote($this->pricer, $this->sink, new RequestReader(), new ResponseMerger(), $this->log);
        }
    };
}

function quoteRequest(array $input = [], ?string $company = 'company-1', string $method = 'POST'): Request
{
    $request = Request::create('/x', $method, $input);
    if ($company !== null) {
        $session = new Store('t', new ArraySessionHandler(10));
        $session->put('company', $company);
        $request->setLaravelSession($session);
    }

    return $request;
}

const PRICED  = ['status' => 'priced', 'quote' => ['currency' => 'CAD', 'total' => 1500, 'lines' => []], 'profile' => 'p', 'version' => 3, 'source' => ['k' => 1]];
const BUILTIN = '[{"uuid":"u1","amount":900,"meta":{},"items":[]}]';

function runQuote(object $fakes, Request $request, string $kind, string $body, int $status = 200): JsonResponse
{
    return $fakes->middleware()->handle($request, fn () => new JsonResponse(json_decode($body), $status), $kind);
}

test('internal list gets the quote appended and nothing else changes', function () {
    $fakes = quoteFakes(PRICED);
    $body  = json_decode(runQuote($fakes, quoteRequest(['service' => 'all']), 'internal', BUILTIN)->getContent());

    expect($body)->toHaveCount(2)
        ->and($body[0])->toEqual(json_decode('{"uuid":"u1","amount":900,"meta":{},"items":[]}'))
        ->and($body[1]->uuid)->toBe('q-1')
        ->and($body[1]->service_rate_name)->toBe('Extended Service Rates')
        ->and($fakes->created[0][0])->toBe('company-1')
        ->and($fakes->created[0][3])->toBeInstanceOf(DateTimeImmutable::class);
    expect($fakes->created[0][3]->getTimestamp())->toBeGreaterThan(time() + 3000)->toBeLessThan(time() + 3700);
});

test('the empty meta object survives the merge', function () {
    $out = runQuote(quoteFakes(PRICED), quoteRequest(), 'internal', BUILTIN)->getContent();

    expect($out)->toContain('"meta":{}');
});

test('api resource collection, bare or wrapped, gets a public-shaped quote', function (string $body, bool $wrapped) {
    $out  = json_decode(runQuote(quoteFakes(PRICED), quoteRequest(), 'api', $body)->getContent());
    $list = $wrapped ? $out->data : $out;

    expect($list)->toHaveCount(2)
        ->and($list[1]->id)->toBe('quote_x')
        ->and(isset($list[1]->uuid))->toBeFalse()
        ->and($list[1]->service_rate)->toBeNull()
        ->and($list[1]->items[0]->code)->toBe('base')
        ->and($list[0]->id)->toBe('quote_a');
    if ($wrapped) {
        expect($out->links ?? null)->toBe('keep');
    }
})->with([
    'bare'    => ['[{"id":"quote_a"}]', false],
    'wrapped' => ['{"data":[{"id":"quote_a"}],"links":"keep"}', true],
]);

test('service rates list gets the dropdown entry without rating, only when order rating is on', function (bool $enabled, int $count) {
    Database::fresh();
    Database::seed();
    Subjects::settings('a', Stores::profile('a')->uuid, $enabled);
    $fakes = quoteFakes(PRICED);
    $out   = json_decode(runQuote($fakes, quoteRequest([], Database::company('a'), 'GET'), 'rates', '[{"uuid":"r1","service_name":"Std"}]')->getContent());

    expect($out)->toHaveCount($count)
        ->and($fakes->priced)->toBeNull();
    if ($enabled) {
        expect($out[1]->id)->toBe('extended-service-rates')
            ->and($out[1]->uuid)->toBe('extended-service-rates')
            ->and($out[1]->service_name)->toBe('Extended Service Rates');
    }
})->with([[true, 2], [false, 1]]);

test('a company with no settings gets no dropdown entry', function () {
    Database::fresh();
    Database::seed();
    $out = json_decode(runQuote(quoteFakes(PRICED), quoteRequest([], Database::company('a'), 'GET'), 'rates', '[{"uuid":"r1"}]')->getContent());

    expect($out)->toHaveCount(1);
});

test('the reader gives an entity its meta as attributes and turns a contact public id into the uuid', function () {
    Database::fresh();
    Database::seed();
    Capsule::table('contacts')->where('uuid', Database::customer('a'))->update(['public_id' => 'contact_abc']);
    $request = quoteRequest(['customer' => 'contact_abc', 'payload' => ['entities' => [['type' => 'box', 'meta' => ['fragile' => true]]]]], Database::company('a'));

    $subject = (new RequestReader())->read($request);

    expect($subject->customerUuid)->toBe(Database::customer('a'))
        ->and($subject->customerIsContact)->toBeTrue()
        ->and($subject->entities[0]['attributes'])->toBe(['fragile' => true]);
});

test('the console quote request has no customer, so the order form panel sends it in the extension\'s meta', function () {
    Database::fresh();
    Database::seed();
    $request = quoteRequest(['meta' => ['extended_service_rates' => ['service_rate' => 'distance', 'customer' => Database::customer('a')]]], Database::company('a'));

    $subject = (new RequestReader())->read($request);

    expect($subject->customerUuid)->toBe(Database::customer('a'))
        ->and($subject->customerIsContact)->toBeTrue()
        ->and($subject->inputs)->toBe(['service_rate' => 'distance']);
});

test('a customer on the request itself wins over the one in the meta', function () {
    $request = quoteRequest(['customer' => 'c-1', 'meta' => ['extended_service_rates' => ['customer' => 'c-2']]]);

    expect((new RequestReader())->read($request)->customerUuid)->toBe('c-1');
});

test('choosing the extended entry shows only that quote', function () {
    $out = json_decode(runQuote(quoteFakes(PRICED), quoteRequest(['service' => 'extended-service-rates']), 'internal', BUILTIN)->getContent());

    expect($out)->toHaveCount(1)->and($out[0]->uuid)->toBe('q-1');
});

test('a built-in selection, single, or facilitator request appends nothing and prices nothing', function (array $input) {
    $fakes = quoteFakes(PRICED);
    $out   = runQuote($fakes, quoteRequest($input), 'internal', BUILTIN)->getContent();

    expect($out)->toBe(json_encode(json_decode(BUILTIN)))->and($fakes->priced)->toBeNull();
})->with([
    'a service rate' => [['service' => 'a-service-rate-uuid']],
    'single'         => [['single' => true]],
    'facilitator'    => [['facilitator' => 'integrated_vendor_x']],
]);

test('skipped, failed, thrown, unreadable and non-json answers stay as they were', function (string $case) {
    $result = match ($case) {
        'skipped' => ['status' => 'skipped', 'reason' => 'no-profile'],
        'failed'  => ['status' => 'failed', 'key' => 'extended-service-rates.x', 'params' => []],
        default   => PRICED,
    };
    $fakes   = quoteFakes($result);
    $request = quoteRequest($case === 'no company' ? [] : ['payload' => $case === 'payload id' ? 'payload_x' : []], $case === 'no company' ? null : 'company-1');
    if ($case === 'thrown') {
        $fakes->pricer = new class implements QuotePricer {
            public function price(RatingSubject $subject): array
            {
                throw new RuntimeException('boom');
            }
        };
    }
    $body     = $case === 'object' ? '{"error":"x"}' : BUILTIN;
    $response = runQuote($fakes, $request, 'internal', $body, $case === 'status' ? 422 : 200);

    expect($response->getContent())->toBe(json_encode(json_decode($body)))->and($response->getStatusCode())->toBe(200)
        ->and($fakes->created)->toBe([]);
    if ($case === 'thrown' || $case === 'failed') {
        expect($fakes->logs)->not->toBe([]);
    }
})->with(['skipped', 'failed', 'thrown', 'payload id', 'no company', 'object']);

test('an error status is returned untouched', function () {
    $fakes    = quoteFakes(PRICED);
    $response = runQuote($fakes, quoteRequest(), 'internal', '[]', 422);

    expect($response->getStatusCode())->toBe(422)->and($response->getContent())->toBe('[]')->and($fakes->priced)->toBeNull();
});

test('the company comes from the credential session, never the request body', function () {
    $fakes = quoteFakes(PRICED);
    runQuote($fakes, quoteRequest(['company' => 'evil', 'company_uuid' => 'evil'], 'company-1'), 'internal', BUILTIN);

    expect($fakes->priced->company)->toBe('company-1')->and($fakes->created[0][0])->toBe('company-1');
});

test('with no session the authenticated user supplies the company', function () {
    $request = quoteRequest([], null);
    $request->setUserResolver(fn () => (object) ['company_uuid' => 'company-9']);

    expect((new RequestReader())->read($request)?->company)->toBe('company-9');
    expect((new RequestReader())->read(quoteRequest([], null)))->toBeNull();
});

test('the reader maps the order form request to a subject', function () {
    $subject = (new RequestReader())->read(quoteRequest([
        'payload'      => ['entities' => [['type' => 'box', 'weight' => 2], 'junk']],
        'distance'     => 12345.6,
        'scheduled_at' => '2026-12-05 10:00:00',
        'customer'     => ['uuid' => 'c-1', 'type' => 'Fleetbase\\FleetOps\\Models\\Contact'],
        'meta'         => ['extended_service_rates' => ['service_rate' => 'x']],
    ]));

    expect($subject->orderUuid)->toBeNull()
        ->and($subject->entities)->toBe([['type' => 'box', 'weight' => 2]])
        ->and($subject->distanceMeters)->toBe(12346)
        ->and($subject->scheduledAt)->toBe('2026-12-05 10:00:00')
        ->and($subject->customerUuid)->toBe('c-1')
        ->and($subject->customerIsContact)->toBeTrue()
        ->and($subject->inputs)->toBe(['service_rate' => 'x']);

    $plain = (new RequestReader())->read(quoteRequest(['customer_uuid' => 'c-2', 'customer_type' => 'Fleetbase\\Models\\User']));
    expect($plain->customerIsContact)->toBeFalse()->and($plain->inputs)->toBe([])->and($plain->distanceMeters)->toBeNull();
});

test('registration adds the middleware to exactly the three Fleet-Ops routes', function (string $action, ?string $kind) {
    $events = new Dispatcher();
    Registration::register($events);
    $route = new Route('GET', 'x', ['uses' => $action, 'controller' => $action]);
    $events->dispatch(new RouteMatched($route, Request::create('/x')));

    expect($route->middleware())->toBe($kind === null ? [] : [AppendExtendedQuote::class . ':' . $kind]);
})->with([
    'preliminary'   => ['Fleetbase\FleetOps\Http\Controllers\Internal\v1\ServiceQuoteController@preliminaryQuery', 'internal'],
    'public query'  => ['Fleetbase\FleetOps\Http\Controllers\Api\v1\ServiceQuoteController@query', 'api'],
    'for route'     => ['Fleetbase\FleetOps\Http\Controllers\Internal\v1\ServiceRateController@getServicesForRoute', 'rates'],
    'internal list' => ['Fleetbase\FleetOps\Http\Controllers\Internal\v1\ServiceQuoteController@query', null],
    'rates list'    => ['Fleetbase\FleetOps\Http\Controllers\Internal\v1\ServiceRateController@query', null],
    'quote find'    => ['Fleetbase\FleetOps\Http\Controllers\Api\v1\ServiceQuoteController@find', null],
]);

test('a request with no scheduled time is priced as if picked up now', function () {
    $before  = new DateTimeImmutable('-2 seconds', new DateTimeZone('UTC'));
    $subject = (new RequestReader())->read(quoteRequest(['distance' => 1000]));

    expect($subject->scheduledAt)->toBeNull()
        ->and(new DateTimeImmutable($subject->createdAt, new DateTimeZone('UTC')))->toBeGreaterThan($before);
});

// A batch-billed customer's price is shown, but no quote is stored, so there is nothing to buy and
// Ledger makes no invoice for the order: Fleet-Ops finds no quote for the id and buys none.
const BATCH_PRICED = ['status' => 'priced', 'batch' => true, 'quote' => ['currency' => 'CAD', 'total' => 1500, 'lines' => [['name' => 'Base', 'billing_code' => 'base', 'quantity' => 3, 'unit_amount' => 500]]], 'profile' => 'p', 'version' => 3, 'source' => []];

test('a batch customer gets a provisional price in the console and no stored quote', function () {
    $fakes = quoteFakes(BATCH_PRICED);
    $body  = json_decode(runQuote($fakes, quoteRequest(), 'internal', BUILTIN)->getContent());

    expect($fakes->created)->toBe([])
        ->and($body)->toHaveCount(2)
        ->and($body[1]->uuid)->toMatch('/^[0-9a-f-]{36}$/')
        ->and($body[1]->public_id)->toBe('Provisional')
        ->and($body[1]->service_rate_name)->toBe('Extended Service Rates, billed by the period')
        ->and($body[1]->amount)->toBe(1500)
        ->and($body[1]->currency)->toBe('CAD')
        ->and($body[1]->items)->toEqual([(object) ['details' => 'Base', 'amount' => 1500, 'code' => 'base']]);
});

test('a batch customer\'s price in the public API has no id to order with', function () {
    $fakes = quoteFakes(BATCH_PRICED);
    $body  = json_decode(runQuote($fakes, quoteRequest(), 'api', '[]')->getContent());

    expect($fakes->created)->toBe([])
        ->and($body[0]->id)->toBeNull()
        ->and($body[0]->amount)->toBe(1500)
        ->and(isset($body[0]->uuid))->toBeFalse();
});

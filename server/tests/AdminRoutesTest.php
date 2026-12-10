<?php

use Fleetbase\ExtendedServiceRates\Providers\ExtendedServiceRatesServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;

// The console's endpoints: each sits behind Fleetbase's console session middleware, and each
// action asks the authorizer first, since Fleetbase checks no permissions for these controllers.

/**
 * @return array<string, array{middleware: list<string>, action: string}>
 */
function adminRoutes(): array
{
    $container = new Container();
    Container::setInstance($container);
    $router = new Router(new Dispatcher($container), $container);
    $container->instance('router', $router);
    $container->instance('config', new Illuminate\Config\Repository([]));
    Facade::setFacadeApplication($container);
    Facade::clearResolvedInstances();
    Route::swap($router);

    require __DIR__ . '/../src/routes.php';

    $routes = [];
    foreach ($router->getRoutes()->getRoutes() as $route) {
        foreach ($route->methods() as $method) {
            if ($method !== 'HEAD') {
                $routes["$method /" . $route->uri()] = [
                    'middleware' => array_values($route->gatherMiddleware()),
                    'action'     => $route->getActionName(),
                ];
            }
        }
    }
    ksort($routes);

    return $routes;
}

test('the console endpoints are the admin page\'s, behind the console session', function () {
    $routes = adminRoutes();

    expect(array_keys($routes))->toBe([
        'DELETE /extended-service-rates/int/v1/admin/dated-changes/{uuid}',
        'DELETE /extended-service-rates/int/v1/admin/manual-charges/{uuid}',
        'GET /extended-service-rates/int/v1/admin/contacts',
        'GET /extended-service-rates/int/v1/admin/dated-changes',
        'GET /extended-service-rates/int/v1/admin/form',
        'GET /extended-service-rates/int/v1/admin/holiday-calendars',
        'GET /extended-service-rates/int/v1/admin/holiday-calendars/{country}',
        'GET /extended-service-rates/int/v1/admin/order-form-options',
        'GET /extended-service-rates/int/v1/admin/orders/{order}/manual-charges',
        'GET /extended-service-rates/int/v1/admin/orders/{order}/rating',
        'GET /extended-service-rates/int/v1/admin/profiles',
        'GET /extended-service-rates/int/v1/admin/profiles/{key}',
        'GET /extended-service-rates/int/v1/admin/rate-lists',
        'GET /extended-service-rates/int/v1/admin/rate-lists/{uuid}',
        'GET /extended-service-rates/int/v1/admin/rate-lists/{uuid}/export',
        'GET /extended-service-rates/int/v1/admin/samples',
        'GET /extended-service-rates/int/v1/admin/settings',
        'POST /extended-service-rates/int/v1/admin/dated-changes',
        'POST /extended-service-rates/int/v1/admin/order-form/service-prices',
        'POST /extended-service-rates/int/v1/admin/orders/{order}/manual-charges',
        'POST /extended-service-rates/int/v1/admin/orders/{order}/rating',
        'POST /extended-service-rates/int/v1/admin/preview',
        'POST /extended-service-rates/int/v1/admin/profiles',
        'POST /extended-service-rates/int/v1/admin/rate-lists/{uuid}/import',
        'PUT /extended-service-rates/int/v1/admin/customers/{customer}',
        'PUT /extended-service-rates/int/v1/admin/profiles/{key}',
        'PUT /extended-service-rates/int/v1/admin/profiles/{key}/archived',
        'PUT /extended-service-rates/int/v1/admin/profiles/{key}/name',
        'PUT /extended-service-rates/int/v1/admin/rate-lists/{uuid}/rows',
        'PUT /extended-service-rates/int/v1/admin/settings',
    ]);
    foreach ($routes as $name => $route) {
        expect($route['middleware'])->toBe(['fleetbase.protected'], $name);
    }
});

test('every console action asks the authorizer before anything else', function () {
    foreach (adminRoutes() as $name => $route) {
        [$class, $method] = explode('@', $route['action']);
        $reflection       = new ReflectionMethod($class, $method);
        $lines            = file((string) $reflection->getFileName());
        $body             = implode('', array_slice($lines, $reflection->getStartLine(), 4));

        expect($body)->toMatch('/\$refused = Authorizer::refusal\(\$request, /', $name);
    }
});

// A preview reads any customer's overrides and rate list rows, so "see extension" (which a charges-only user
// holds) is not enough. The form spec and holiday calendars are bundled data with no customer in them.
// An order's manual charges are added and removed with "manage manual-charge"; the profile and rate list
// permissions may read them too.
test('only reading rights open the preview, only seeing opens the bundled data, only charges open charges', function () {
    $needs = [
        'POST /extended-service-rates/int/v1/admin/preview'                        => 'PROFILES, Authorizer::RATE_LISTS',
        'GET /extended-service-rates/int/v1/admin/form'                            => 'SEE',
        'GET /extended-service-rates/int/v1/admin/holiday-calendars'               => 'SEE',
        'GET /extended-service-rates/int/v1/admin/order-form-options'              => 'SEE',
        'POST /extended-service-rates/int/v1/admin/order-form/service-prices'      => 'SEE',
        'GET /extended-service-rates/int/v1/admin/holiday-calendars/{country}'     => 'SEE',
        'GET /extended-service-rates/int/v1/admin/orders/{order}/manual-charges'   => 'CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS',
        'POST /extended-service-rates/int/v1/admin/orders/{order}/manual-charges'  => 'CHARGES',
        'DELETE /extended-service-rates/int/v1/admin/manual-charges/{uuid}'        => 'CHARGES',
        'GET /extended-service-rates/int/v1/admin/orders/{order}/rating'           => 'CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS',
        'POST /extended-service-rates/int/v1/admin/orders/{order}/rating'          => 'PROFILES',
    ];
    foreach (adminRoutes() as $name => $route) {
        [$class, $method] = explode('@', $route['action']);
        $reflection       = new ReflectionMethod($class, $method);
        $lines            = file((string) $reflection->getFileName());
        $body             = implode('', array_slice($lines, $reflection->getStartLine(), 4));

        if (isset($needs[$name])) {
            expect($body)->toContain('Authorizer::refusal($request, Authorizer::' . $needs[$name] . ')');
        } else {
            expect($body)->not->toContain('Authorizer::SEE');
        }
    }
});

test('the provider loads the routes', function () {
    $source = (string) file_get_contents((new ReflectionClass(ExtendedServiceRatesServiceProvider::class))->getFileName());

    expect($source)->toContain("\$this->loadRoutesFrom(__DIR__ . '/../routes.php');");
});

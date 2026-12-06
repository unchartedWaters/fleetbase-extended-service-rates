<?php

use Fleetbase\ExtendedServiceRates\Auth\Schemas\ExtendedServiceRates;
use Fleetbase\ExtendedServiceRates\Support\Authorizer;

// Fleetbase checks permissions only for resource controllers, so every console controller asks
// the authorizer itself. Portal users are refused on every console route; administrators pass.

// The four permissions, spelled as Fleetbase's three-word "service action resource":
// the console's abilities read only three words, and schema policies refuse other names.
test('the permission schema makes the four permissions', function () {
    $schema = new ExtendedServiceRates();

    expect($schema->name)->toBe('extended-service-rates')
        ->and($schema->permissions)->toBe(['manage rating-profile', 'manage rate-list', 'manage manual-charge'])
        ->and($schema->resources)->toBe([])
        ->and($schema->guards)->toBe(['sanctum']);
    foreach ($schema->policies as $policy) {
        foreach ($policy['permissions'] as $permission) {
            expect(count(explode(' ', "extended-service-rates $permission")))->toBe(3);
        }
    }
    expect(array_column($schema->policies, 'name'))->toBe(['ExtendedServiceRatesManager', 'ExtendedServiceRatesRateLists']);
});

test('the authorizer decides by user type and held permissions', function (
    ?string $type,
    array $held,
    array $needed,
    bool $allowed,
) {
    expect(Authorizer::allows($type, $held, $needed))->toBe($allowed);
})->with([
    'no user'                         => [null, [], [Authorizer::SEE], false],
    'a portal user, even with rights' => ['customer', ['extended-service-rates *'], [Authorizer::SEE], false],
    'an administrator'                => ['admin', [], [Authorizer::PROFILES], true],
    'a user with nothing'             => ['user', [], [Authorizer::SEE], false],
    'see extension to see'            => ['user', ['extended-service-rates see extension'], [Authorizer::SEE], true],
    'see extension is not manage'     => ['user', ['extended-service-rates see extension'], [Authorizer::PROFILES], false],
    'the wildcard'                    => ['user', ['extended-service-rates *'], [Authorizer::PROFILES], true],
    'one of the needed'               => [
        'user',
        ['extended-service-rates manage rate-list'],
        [Authorizer::PROFILES, Authorizer::RATE_LISTS],
        true,
    ],
    'a manage permission implies see' => ['user', ['extended-service-rates manage rate-list'], [Authorizer::SEE], true],
    'manual charges is not profiles'  => [
        'user',
        ['extended-service-rates manage manual-charge'],
        [Authorizer::PROFILES],
        false,
    ],
    'manual charges cannot read customers' => [
        'user',
        ['extended-service-rates manage manual-charge'],
        [Authorizer::PROFILES, Authorizer::RATE_LISTS],
        false,
    ],
    'charges with nothing'               => ['user', [], [Authorizer::CHARGES], false],
    'charges with see extension only'    => ['user', ['extended-service-rates see extension'], [Authorizer::CHARGES], false],
    'charges with profiles only'         => ['user', ['extended-service-rates manage rating-profile'], [Authorizer::CHARGES], false],
    'charges with rate lists only'       => ['user', ['extended-service-rates manage rate-list'], [Authorizer::CHARGES], false],
    'charges with manage manual-charge'  => ['user', ['extended-service-rates manage manual-charge'], [Authorizer::CHARGES], true],
    'charges with the wildcard'          => ['user', ['extended-service-rates *'], [Authorizer::CHARGES], true],
    'charges for an administrator'       => ['admin', [], [Authorizer::CHARGES], true],
    'charges for a customer'             => ['customer', ['extended-service-rates manage manual-charge'], [Authorizer::CHARGES], false],
    'reading charges with profiles'      => ['user', ['extended-service-rates manage rating-profile'], [Authorizer::CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS], true],
    'reading charges with rate lists'    => ['user', ['extended-service-rates manage rate-list'], [Authorizer::CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS], true],
    'reading charges with see only'      => ['user', ['extended-service-rates see extension'], [Authorizer::CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS], false],
    'reading charges with nothing'       => ['user', [], [Authorizer::CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS], false],
    'reading charges for a customer'     => ['customer', ['extended-service-rates manage rate-list'], [Authorizer::CHARGES, Authorizer::PROFILES, Authorizer::RATE_LISTS], false],
    'retrying rating with charges only'  => ['user', ['extended-service-rates manage manual-charge'], [Authorizer::PROFILES], false],
    'retrying rating with profiles'      => ['user', ['extended-service-rates manage rating-profile'], [Authorizer::PROFILES], true],
    'another extension\'s wildcard'      => ['user', ['fleet-ops *'], [Authorizer::SEE], false],
    'a driver'                           => ['driver', ['extended-service-rates *'], [Authorizer::SEE], false],
    'a contact'                          => ['contact', ['extended-service-rates *'], [Authorizer::SEE], false],
    'nothing needed is still refused'    => ['user', ['extended-service-rates *'], [], false],
]);

// Whoever may change Fleet-Ops Service Rates may change Extended Service Rates, except manual charges.
test('Fleet-Ops service rate permissions open the extension', function (
    string $type,
    array $held,
    array $needed,
    bool $allowed,
) {
    expect(Authorizer::allows($type, $held, $needed))->toBe($allowed);
})->with([
    'update opens profiles'       => ['user', ['fleet-ops update service-rate'], [Authorizer::PROFILES], true],
    'create opens rate lists'     => ['user', ['fleet-ops create service-rate'], [Authorizer::RATE_LISTS], true],
    'delete opens see'            => ['user', ['fleet-ops delete service-rate'], [Authorizer::SEE], true],
    'the wildcard opens profiles' => ['user', ['fleet-ops * service-rate'], [Authorizer::PROFILES], true],
    'viewing is not managing'     => [
        'user',
        ['fleet-ops list service-rate', 'fleet-ops see service-rate'],
        [Authorizer::PROFILES],
        false,
    ],
    'charges stay separate'       => ['user', ['fleet-ops update service-rate'], [Authorizer::CHARGES], false],
    'reading charges is allowed'  => [
        'user',
        ['fleet-ops update service-rate'],
        [Authorizer::CHARGES, Authorizer::PROFILES],
        true,
    ],
    'another fleet-ops resource'  => ['user', ['fleet-ops update order'], [Authorizer::PROFILES], false],
    'a customer is refused'       => ['customer', ['fleet-ops update service-rate'], [Authorizer::PROFILES], false],
]);

test('only an administrator or the wildcard may do what is for administrators', function (?string $type, array $held, bool $allowed) {
    expect(Authorizer::allowsAdministrator($type, $held))->toBe($allowed);
})->with([
    'no user'                 => [null, [], false],
    'an administrator'        => ['admin', [], true],
    'the wildcard'            => ['user', ['extended-service-rates *'], true],
    'managing profiles'       => ['user', ['extended-service-rates manage rating-profile'], false],
    'changing service rates'  => ['user', ['fleet-ops * service-rate'], false],
    'a portal user'           => ['customer', ['extended-service-rates *'], false],
]);

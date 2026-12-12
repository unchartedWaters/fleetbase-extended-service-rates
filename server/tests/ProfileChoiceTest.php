<?php

use Fleetbase\ExtendedServiceRates\Models\Customer;
use Fleetbase\ExtendedServiceRates\Orders\ProfileChoice;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;
use Fleetbase\ExtendedServiceRates\Tests\Support\Subjects;

// Which profile prices a subject: the customer's own, else the company default.

beforeEach(function () {
    Database::fresh();
    Database::seed();
});

function choice(string $company = 'a', array $changes = []): ProfileChoice
{
    return ProfileChoice::for(Database::company($company), Subjects::subject($company, $changes));
}

function nullProfileCustomer(string $company = 'a'): Customer
{
    return Customer::createWith([
        'company_uuid'  => Database::company($company),
        'customer_uuid' => Database::customer($company),
        'profile_uuid'  => null,
        'overrides'     => ['rating_methods.distance.per_meter.rate' => 300],
    ]);
}

test('without settings there is no profile', function () {
    $choice = choice();

    expect($choice->profile)->toBeNull()->and($choice->customer)->toBeNull()->and($choice->reason)->toBe('none');
});

test('an order with no customer gets the default profile', function () {
    $default = Stores::profile('a');
    Subjects::settings('a', $default->uuid);

    $choice = choice();

    expect($choice->profile?->uuid)->toBe($default->uuid)
        ->and($choice->customer)->toBeNull()
        ->and($choice->reason)->toBe('default-profile');
});

test('a customer that is not a contact gets the default profile and none of its overrides', function () {
    $default = Stores::profile('a');
    Subjects::settings('a', $default->uuid);
    Stores::customer('a', $default, ['rating_methods.distance.per_meter.rate' => 300]);

    $choice = choice('a', ['customerUuid' => Database::customer('a'), 'customerIsContact' => false]);

    expect($choice->profile?->uuid)->toBe($default->uuid)->and($choice->customer)->toBeNull();
});

test('a contact with its own profile gets it', function () {
    $default = Stores::profile('a');
    $own     = Stores::profile('a', null, 'own');
    Subjects::settings('a', $default->uuid);
    $customer = Stores::customer('a', $own);

    $choice = choice('a', ['customerUuid' => Database::customer('a'), 'customerIsContact' => true]);

    expect($choice->profile?->uuid)->toBe($own->uuid)
        ->and($choice->customer?->uuid)->toBe($customer->uuid)
        ->and($choice->reason)->toBe('customer-profile');
});

test('a contact whose row has no profile gets the default profile and its row', function () {
    $default = Stores::profile('a');
    Subjects::settings('a', $default->uuid);
    $customer = nullProfileCustomer();

    $choice = choice('a', ['customerUuid' => Database::customer('a'), 'customerIsContact' => true]);

    expect($choice->profile?->uuid)->toBe($default->uuid)->and($choice->customer?->uuid)->toBe($customer->uuid);
});

test('another company\'s default profile is never used', function () {
    Subjects::settings('b', Stores::profile('b')->uuid);

    expect(choice('a')->profile)->toBeNull()
        ->and(fn () => Subjects::settings('a', Stores::profileOf('b')->uuid))
        ->toThrow(Fleetbase\ExtendedServiceRates\Models\CrossCompanyReference::class);
});

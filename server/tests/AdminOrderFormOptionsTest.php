<?php

use Fleetbase\ExtendedServiceRates\Admin\OrderFormOptions;
use Fleetbase\ExtendedServiceRates\Models\RateListRow;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\Profiles;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;
use Fleetbase\ExtendedServiceRates\Tests\Support\Subjects;

// What the console's order form offers a customer.

beforeEach(function () {
    Database::fresh();
    Database::seed();
});

function formOptions(?string $customer, string $company = 'a'): array
{
    return (new OrderFormOptions(Database::company($company)))->for($customer);
}

test('nothing is offered while order rating is off or there is no default profile', function () {
    $profile = Stores::profile('a');
    $off     = ['enabled' => false, 'service_rates' => [], 'rows' => [], 'attributes' => []];

    expect(formOptions(Database::customer('a')))->toBe($off);
    Subjects::settings('a', $profile->uuid, false);
    expect(formOptions(Database::customer('a')))->toBe($off);
});

test('a customer without a row gets the default profile\'s rate methods and order attributes', function () {
    $profile = Stores::profile('a');
    Subjects::settings('a', $profile->uuid);

    $options = formOptions(Database::customer('a'));

    expect($options['enabled'])->toBeTrue()
        ->and($options['rows'])->toBe([])
        ->and($options['service_rates'])->not->toBe([])
        ->and(array_keys($options['service_rates'][0]))->toBe(['key', 'name'])
        ->and(formOptions(null))->toBe($options)
        ->and(formOptions('not-a-contact'))->toBe($options);
    foreach ($options['attributes'] as $attribute) {
        expect(array_keys($attribute))->toBe(['key', 'label', 'type', 'choices', 'unit', 'service', 'price']);
    }
});

test('a choice attribute offers its choices and a number attribute its unit; order-scope attributes only', function () {
    $definition = Profiles::set(Profiles::example(), 'attributes.1', [
        'key'     => 'level', 'name' => 'Service level', 'scope' => 'order', 'type' => 'choice', 'required' => false,
        'choices' => [['key' => 'std', 'name' => 'Standard'], ['key' => 'rush', 'name' => 'Rush']],
    ]);
    $definition = Profiles::set($definition, 'attributes.2', [
        'key' => 'wait', 'name' => 'Waiting', 'scope' => 'order', 'type' => 'number', 'required' => false, 'unit' => 'h',
    ]);
    $definition = Profiles::set($definition, 'attributes.3', [
        'key' => 'fragile', 'name' => 'Fragile', 'scope' => 'entity', 'type' => 'boolean', 'required' => false,
    ]);
    Subjects::settings('a', Stores::profile('a', $definition)->uuid);

    $byKey = [];
    foreach (formOptions(Database::customer('a'))['attributes'] as $attribute) {
        $byKey[$attribute['key']] = $attribute;
    }

    expect(array_keys($byKey))->toBe(['extra', 'level', 'wait'])
        ->and($byKey['level']['choices'])->toBe([['key' => 'std', 'label' => 'Standard'], ['key' => 'rush', 'label' => 'Rush']])
        ->and($byKey['level']['unit'])->toBeNull()
        ->and($byKey['wait']['unit'])->toBe('h')
        ->and($byKey['wait']['choices'])->toBe([])
        ->and($byKey['extra']['choices'])->toBe([]);
});

test('an attribute marked as a service says so, and the others do not', function () {
    $definition = Profiles::set(Profiles::example(), 'attributes.1', [
        'key' => 'rush', 'name' => 'Rush handling', 'scope' => 'order', 'type' => 'boolean', 'required' => false, 'service' => true,
    ]);
    Subjects::settings('a', Stores::profile('a', $definition)->uuid);

    $flags = [];
    foreach (formOptions(Database::customer('a'))['attributes'] as $attribute) {
        $flags[$attribute['key']] = $attribute['service'];
    }

    expect($flags)->toBe(['extra' => false, 'rush' => true]);
});

function serviceProfile(array $fee = []): array
{
    $definition = Profiles::set(Profiles::example(), 'attributes.0', [
        'key' => 'extra', 'name' => 'Extra handling', 'scope' => 'order', 'type' => 'boolean', 'required' => false, 'service' => true,
    ]);

    return $fee === [] ? $definition : Profiles::set($definition, 'fees.0', $fee + $definition['fees'][0]);
}

function servicePrices(array $definition, ?array $overrides = null): array
{
    $profile = Stores::profile('a', $definition);
    Subjects::settings('a', $profile->uuid);
    Stores::customer('a', $profile, $overrides);
    $prices = [];
    foreach (formOptions(Database::customer('a'))['attributes'] as $attribute) {
        $prices[$attribute['key']] = $attribute['price'];
    }

    return $prices;
}

test('a service whose fee is a fixed amount shows that price, and other attributes show none', function () {
    expect(servicePrices(serviceProfile()))->toBe(['extra' => ['amount' => 1600, 'currency' => 'USD']]);
});

test('a service shows the customer\'s own amount when an override changes the fee', function () {
    expect(servicePrices(serviceProfile(), ['fees.extra_handling.amount' => 2100]))
        ->toBe(['extra' => ['amount' => 2100, 'currency' => 'USD']]);
});

test('a service shows no price when what it costs depends on the order', function (array $fee) {
    expect(servicePrices(serviceProfile($fee)))->toBe(['extra' => null]);
})->with([
    'per entity'      => [['charge' => 'per_entity']],
    'with a cap'      => [['maximum' => 5000]],
    'with a date'     => [['effective_from' => '2999-01-01']],
    'turned off'      => [['enabled' => false]],
]);

test('a customer on the default offers its own rows only', function () {
    $profile = Stores::profile('a');
    Subjects::settings('a', $profile->uuid);
    Stores::for('a')->saveCustomer(Database::customer('a'), null);
    $own   = Stores::rateList('a', Fleetbase\ExtendedServiceRates\Models\Customer::firstOf(
        Fleetbase\ExtendedServiceRates\Models\Customer::ofCompany(Database::company('a')),
    ), 'North');
    Stores::for('a')->saveRows($own, 'rows', [['values' => Stores::row('R1')]]);
    $other = Stores::rateList('a', Stores::for('a')->saveCustomer(Database::customer('a', 2), null), 'Other');
    Stores::for('a')->saveRows($other, 'rows', [['values' => Stores::row('R2')]]);

    $rows = formOptions(Database::customer('a'))['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['label'])->toBe('North: R1')
        ->and($rows[0]['uuid'])->toBe(RateListRow::firstOf(RateListRow::ofCompany(Database::company('a'))->where('rate_list_uuid', $own->uuid))->uuid);
});

test('the customer\'s own profile decides, and another company\'s customer gets the default only', function () {
    $default = Stores::profile('a');
    Subjects::settings('a', $default->uuid);
    $own = Stores::profile('a', null, 'own');
    Stores::for('a')->saveCustomer(Database::customer('a'), $own);
    Stores::profile('b');

    expect(formOptions(Database::customer('a'))['enabled'])->toBeTrue()
        ->and(formOptions(Database::customer('b'))['rows'])->toBe([]);
});

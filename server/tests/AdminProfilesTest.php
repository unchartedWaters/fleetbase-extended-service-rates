<?php

use Fleetbase\ExtendedServiceRates\Admin\AdminRefused;
use Fleetbase\ExtendedServiceRates\Admin\Profiles;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\Profiles as ExampleProfiles;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;

// The admin page's profiles: the list, each version, and the editor's create and save, with every
// refusal shaped for the console.

beforeEach(function () {
    Database::fresh();
    Database::seed();
});

function adminProfiles(string $company = 'a'): Profiles
{
    return new Profiles(Database::company($company), static fn () => new DateTimeImmutable(Stores::NOW));
}

/**
 * @return array<string, mixed> the refusal's body, with its status under "status"
 */
function adminRefusal(Closure $call): array
{
    try {
        $call();
    } catch (AdminRefused $refused) {
        return ['status' => $refused->status] + $refused->body;
    }

    throw new LogicException('not refused');
}

test('the list shows each of the company\'s profiles with its current version and customers', function () {
    $profile = Stores::profile('a');
    Stores::for('a')->addVersion($profile, ExampleProfiles::variant(2), Database::user('a'));
    Stores::customer('a', $profile);
    Stores::profile('b');

    $list = adminProfiles()->list();

    expect($list)->toHaveCount(1)
        ->and($list[0])->toMatchArray([
            'key'             => 'main',
            'name'            => 'Main',
            'currency'        => 'USD',
            'distance_unit'   => 'km',
            'current_version' => 2,
            'customers'       => 1,
            'saved_by'        => ['uuid' => Database::user('a'), 'name' => 'User a'],
        ])
        ->and($list[0]['saved_at'])->toBeString();
});

test('a version shows its definition and every version of the profile', function () {
    $profile = Stores::profile('a');
    $changed = ExampleProfiles::set(ExampleProfiles::example(), 'products.0.name', 'Renamed');
    Stores::for('a')->addVersion($profile, $changed, Database::user('a'));

    $current = adminProfiles()->show('main');
    $first   = adminProfiles()->show('main', 1);

    expect($current['version']['number'])->toBe(2)
        ->and($current['version']['definition']['products'][0]['name'])->toBe('Renamed')
        ->and($current['version']['saved_by']['name'])->toBe('User a')
        ->and($first['version']['definition'])->toBe(ExampleProfiles::example())
        ->and($first['version']['saved_by'])->toBeNull()
        ->and(array_column($current['versions'], 'number'))->toBe([2, 1]);
});

test('another company\'s profile, or a missing version, is not found', function () {
    Stores::profile('b');
    Stores::profile('a', null, 'own');

    expect(adminRefusal(fn () => adminProfiles()->show('main')))
        ->toMatchArray(['status' => 404, 'refused' => 'not-found'])
        ->and(adminRefusal(fn () => adminProfiles()->show('own', 9)))->toMatchArray(['status' => 404])
        ->and(adminRefusal(fn () => adminProfiles()->save('main', ExampleProfiles::variant(3), 1, [], null)))
        ->toMatchArray(['status' => 404]);
});

test('creating a profile saves version 1', function () {
    $shown = adminProfiles()->create('new', 'New', ExampleProfiles::example(), Database::user('a'));

    expect($shown['key'])->toBe('new')
        ->and($shown['version']['number'])->toBe(1)
        ->and($shown['version']['saved_by']['name'])->toBe('User a');
});

test('an invalid profile is refused with every problem at its position', function () {
    $bad = ExampleProfiles::set(ExampleProfiles::example(), 'fees.0.amount', -1);
    $bad = ExampleProfiles::set($bad, 'products.1.code', '');

    $body = adminRefusal(fn () => adminProfiles()->create('new', 'New', $bad, null));

    expect($body['status'])->toBe(422)
        ->and($body['refused'])->toBe('invalid')
        ->and(array_column($body['problems'], 'path'))->toContain('fees.0.amount', 'products.1.code');
});

test('a key already used is refused', function () {
    Stores::profile('a');

    expect(adminRefusal(fn () => adminProfiles()->create('main', 'Again', ExampleProfiles::example(), null)))
        ->toMatchArray(['status' => 422, 'refused' => 'invalid']);
});

test('saving makes the next version', function () {
    Stores::profile('a');

    $shown = adminProfiles()->save('main', ExampleProfiles::variant(2), 1, [], Database::user('a'));

    expect($shown['current_version'])->toBe(2)
        ->and($shown['version']['saved_by']['name'])->toBe('User a');
});

test('a save built on an older version names who saved the newer one, and when', function () {
    $profile = Stores::profile('a');
    Stores::for('a')->addVersion($profile, ExampleProfiles::variant(2), Database::user('a'));

    $body = adminRefusal(fn () => adminProfiles()->save('main', ExampleProfiles::variant(3), 1, [], null));

    expect($body['status'])->toBe(409)
        ->and($body['refused'])->toBe('outdated')
        ->and($body['newer']['number'])->toBe(2)
        ->and($body['newer']['saved_by']['name'])->toBe('User a')
        ->and($body['newer']['saved_at'])->toBeString();
});

test('a save without a version it was built on replaces the newest', function () {
    $profile = Stores::profile('a');
    Stores::for('a')->addVersion($profile, ExampleProfiles::variant(2));

    expect(adminProfiles()->save('main', ExampleProfiles::variant(3), null, [], null)['current_version'])->toBe(3);
});

test('a save that changes nothing returns the current version without a new one', function () {
    Stores::profile('a');

    $shown = adminProfiles()->save('main', ExampleProfiles::example(), 1, [], Database::user('a'));

    expect($shown['current_version'])->toBe(1)
        ->and($shown['versions'])->toHaveCount(1);
});

test('a key or name that is not valid is refused as a translated problem', function () {
    $body = adminRefusal(fn () => adminProfiles()->create('a/b', '', ExampleProfiles::example(), null));

    expect($body['status'])->toBe(422)
        ->and($body['refused'])->toBe('invalid')
        ->and($body['problems'])->toMatchArray([
            ['path' => 'key', 'key' => 'extended-service-rates.store.key-invalid', 'params' => []],
            ['path' => 'name', 'key' => 'extended-service-rates.store.name-invalid', 'params' => []],
        ]);
});

test('a save that leaves stored entries stale lists them by name, and is saved once all are accepted', function () {
    $profile       = Stores::profile('a');
    $customer      = Stores::customer('a', $profile, ['fees.heavy.minimum' => 500]);
    $rateList      = Stores::rateList('a', $customer, 'North');
    Stores::for('a')->saveRows($rateList, 'rows', [['values' => Stores::row('R1')]]);
    $without  = Stores::withoutFee('heavy');

    $body = adminRefusal(fn () => adminProfiles()->save('main', $without, 1, [], null));

    expect($body['status'])->toBe(409)
        ->and($body['refused'])->toBe('stale')
        ->and($body['stale'])->toHaveCount(1)
        ->and($body['stale'][0])
        ->toMatchArray(['kind' => 'customer', 'uuid' => $customer->uuid, 'label' => 'Customer a 1'])
        ->and($body['stale'][0]['problems'][0]['path'])->toBe('fees.heavy.minimum');

    $saved = adminProfiles()->save('main', $without, 1, [$customer->uuid], null);

    expect($saved['current_version'])->toBe(2);
});

test('accepting only some stale entries saves nothing and lists them again', function () {
    $profile = Stores::profile('a');
    $first   = Stores::customer('a', $profile, ['fees.heavy.minimum' => 500]);
    Stores::for('a')->saveCustomer(Database::customer('a', 2), $profile, ['fees.heavy.maximum' => 900]);

    $body = adminRefusal(fn () => adminProfiles()->save('main', Stores::withoutFee('heavy'), 1, [$first->uuid], null));

    expect($body['refused'])->toBe('stale')
        ->and($body['stale'])->toHaveCount(2)
        ->and(adminProfiles()->show('main')['current_version'])->toBe(1);
});

test('a stale row is named by its rate list and key', function () {
    $profile      = Stores::profile('a');
    $rateList     = Stores::rateList('a', Stores::customer('a', $profile), 'North');
    Stores::for('a')->saveRows($rateList, 'rows', [['values' => Stores::row('R1', ['separate_price' => 300])]]);
    $changed = ExampleProfiles::set(ExampleProfiles::example(), 'rate_structures.0.columns.4.type', 'text');
    $changed = ExampleProfiles::remove($changed, 'entity_types.1');

    $body = adminRefusal(fn () => adminProfiles()->save('main', $changed, 1, [], null));

    expect($body['refused'])->toBe('stale')
        ->and($body['stale'][0])->toMatchArray(['kind' => 'row', 'label' => 'Customer a 1 · North · R1']);
});

test('a profile is renamed without changing its key, versions or customers', function () {
    $profile = Stores::profile('a');
    Stores::customer('a', $profile);

    $renamed = adminProfiles()->rename('main', 'Main courier');

    expect($renamed)->toMatchArray(['key' => 'main', 'name' => 'Main courier', 'current_version' => 1])
        ->and(adminProfiles()->list()[0])->toMatchArray(['name' => 'Main courier', 'customers' => 1]);
});

test('a rename needs a name that fits, and only the company\'s own profile can be renamed', function () {
    Stores::profile('a');
    Stores::profile('b');

    expect(adminRefusal(fn () => adminProfiles()->rename('main', '   ')))->toMatchArray(['status' => 422])
        ->and(adminRefusal(fn () => adminProfiles()->rename('main', str_repeat('x', 256)))['status'])->toBe(422)
        ->and(adminProfiles()->show('main')['name'])->toBe('Main')
        ->and(adminRefusal(fn () => adminProfiles()->rename('missing', 'X'))['status'])->toBe(404)
        ->and(adminProfiles('b')->show('main')['name'])->toBe('Main');
});

test('an unused profile is archived and restored, and keeps its versions', function () {
    Stores::profile('a');
    Stores::profile('a', null, 'other');

    $archived = adminProfiles()->archive('other', true);
    $listed   = array_column(adminProfiles()->list(), 'archived', 'key');

    expect($archived)->toMatchArray(['key' => 'other', 'archived' => true, 'current_version' => 1])
        ->and($listed)->toBe(['main' => false, 'other' => true])
        ->and(adminProfiles()->archive('other', true)['archived'])->toBeTrue()
        ->and(adminProfiles()->archive('other', false)['archived'])->toBeFalse()
        ->and(adminProfiles()->show('other')['version']['number'])->toBe(1);

    adminProfiles()->archive('other', true);

    expect(array_column(adminProfiles()->list(false), 'key'))->toBe(['main']);
});

test('the default profile and a profile with customers cannot be archived', function () {
    $main  = Stores::profile('a');
    $other = Stores::profile('a', null, 'other');
    (new Fleetbase\ExtendedServiceRates\Admin\Settings(Database::company('a')))->save(['default_profile' => 'main']);
    Stores::customer('a', $other);

    $default = adminRefusal(fn () => adminProfiles()->archive('main', true));
    $inUse   = adminRefusal(fn () => adminProfiles()->archive('other', true));

    expect($default['status'])->toBe(422)
        ->and($default['problems'][0]['key'])->toBe('extended-service-rates.store.profile-is-default')
        ->and($inUse['problems'][0]['key'])->toBe('extended-service-rates.store.profile-in-use')
        ->and($inUse['problems'][0]['params'])->toBe(['count' => 1])
        ->and(array_column(adminProfiles()->list(), 'archived'))->toBe([false, false])
        ->and($main->key)->toBe('main');
});

test('only the company\'s own profile can be archived', function () {
    Stores::profile('b');

    expect(adminRefusal(fn () => adminProfiles()->archive('main', true))['status'])->toBe(404)
        ->and(adminProfiles('b')->show('main')['archived'])->toBeFalse();
});

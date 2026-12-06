<?php

use Fleetbase\ExtendedServiceRates\Admin\Profiles;
use Fleetbase\ExtendedServiceRates\Admin\Samples;
use Fleetbase\ExtendedServiceRates\Tests\Support\Database;
use Fleetbase\ExtendedServiceRates\Tests\Support\Stores;

// The sample profiles the new-profile page starts from: each is a complete profile the editor can
// fill in and the server accepts as it stands.

beforeEach(function () {
    Database::fresh();
    Database::seed();
});

test('each sample has a key, a name, a description and a definition', function () {
    $samples = Samples::all();

    expect($samples)->not->toBeEmpty()
        ->and(array_column($samples, 'key'))->toBe(array_values(array_unique(array_column($samples, 'key'))));
    foreach ($samples as $sample) {
        expect($sample['key'])->toMatch('/^[a-z0-9_-]+$/')
            ->and($sample['name'])->toBeString()->not->toBe('')
            ->and($sample['description'])->toBeString()->not->toBe('')
            ->and($sample['definition'])->toBeArray()->toHaveKey('currency');
    }
});

test('every sample is saved as a profile without a change', function () {
    foreach (Samples::all() as $sample) {
        $profiles = new Profiles(Database::company('a'), static fn () => new DateTimeImmutable(Stores::NOW));

        $created = $profiles->create('from-' . $sample['key'], $sample['name'], $sample['definition'], null);

        expect($created)->toMatchArray(['key' => 'from-' . $sample['key'], 'current_version' => 1]);
    }
});

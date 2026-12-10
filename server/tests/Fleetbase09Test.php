<?php

use Fleetbase\ExtendedServiceRates\Tests\Support\Docs;
use Symfony\Component\Yaml\Yaml;

// Fleetbase 0.9 installs an extension's prebuilt engine into a console that was built without it.

test('extension.json declares the Fleetbase 0.9.4 and Fleet-Ops compat ranges', function () {
    $extension = json_decode(Docs::text('extension.json'), true);

    expect($extension['compat'])->toBe([
        'console'    => '>=0.9.4 <0.10.0',
        'api'        => '^2.0.6',
        'extensions' => ['@fleetbase/fleetops-engine' => '>=0.7.4'],
    ]);
});

test('the engine uses the ember-core Fleetbase 0.9 ships and no module the console lacks', function () {
    $package = json_decode(Docs::text('package.json'), true);
    $imports = '';
    $files   = new RecursiveDirectoryIterator(Docs::path('addon'), FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files) as $file) {
        $imports .= $file->getExtension() === 'js' ? (string) file_get_contents($file->getPathname()) : '';
    }

    expect($package['dependencies']['@fleetbase/ember-core'])->toBe('^0.4.3')
        ->and($package['dependencies'])->not->toHaveKey('ember-lifeline')
        ->and($imports)->not->toContain("from 'ember-lifeline'");
});

test('the docs name Fleetbase 0.9.4 as the oldest supported release', function (string $file) {
    expect(Docs::text($file))->toContain('Fleetbase 0.9.4 or later')->not->toContain('Fleetbase 0.9.0 or later');
})->with(['README.md', 'docs/SETUP.md']);

test('the test workflows also run on the fleetbase-0.9 branch', function (string $file) {
    $on = Yaml::parse(Docs::text('.github/workflows/' . $file))['on'];

    expect($on['push']['branches'])->toContain('fleetbase-0.9')
        ->and($on['pull_request']['branches'])->toContain('fleetbase-0.9');
})->with(['server.yml', 'ember.yml', 'eslint.yml', 'registry.yml']);

test('a tag release is accepted only from the fleetbase-0.9 branch', function (string $file) {
    expect(Docs::text('.github/workflows/' . $file))
        ->toContain('git merge-base --is-ancestor HEAD origin/fleetbase-0.9')
        ->not->toContain('origin/main');
})->with(['create-release.yml', 'deploy.yml', 'ember.yml']);

test('the registry publish uses trusted publishing with the pinned Fleetbase CLI action', function () {
    $publish = Yaml::parse(Docs::text('.github/workflows/deploy.yml'))['jobs']['registry_publish'];
    $actions = array_column($publish['steps'], 'uses');
    $isCli   = static fn ($uses): bool => str_starts_with((string) $uses, 'fleetbase/fleetbase-cli/action@');
    $cli     = array_values(array_filter($actions, $isCli));

    expect($publish['permissions'])->toBe(['contents' => 'read', 'id-token' => 'write'])
        ->and(json_encode($publish))->not->toContain('secrets.')
        ->and($cli)->toHaveCount(1)
        ->and($cli[0])->toMatch('/^fleetbase\/fleetbase-cli\/action@[0-9a-f]{40}( #.*)?$/');
});

test('the engine is built against Fleetbase v0.9.4 and no older release is still named', function (string $file) {
    expect(Docs::text($file))->toContain('v0.9.4')->not->toContain('v0.9.3');
})->with(['.github/workflows/deploy.yml', '.github/workflows/runtime-engine.yml', 'docs/SETUP.md']);

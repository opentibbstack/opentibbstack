<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use OpenTibbStack\Core\Core;
use OpenTibbStack\Core\CoreServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

it('declares its service provider in the package manifest', function (): void {
    $manifest = json_decode(
        (string) file_get_contents(__DIR__.'/../../composer.json'),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    expect($manifest['name'])->toBe('opentibbstack/core')
        ->and($manifest['extra']['laravel']['providers'])->toContain(CoreServiceProvider::class);
});

it('exposes a final service provider built on the Laravel base class', function (): void {
    $provider = new ReflectionClass(CoreServiceProvider::class);

    expect($provider->isFinal())->toBeTrue()
        ->and($provider->isSubclassOf(ServiceProvider::class))->toBeTrue();
});

it('binds the core marker as a singleton once the provider is registered', function (): void {
    expect(app()->providerIsLoaded(CoreServiceProvider::class))->toBeTrue()
        ->and(app()->bound(Core::class))->toBeTrue()
        ->and(app(Core::class))->toBe(app(Core::class));
});

it('loads the provider from the package sources, not a copied file', function (): void {
    $file = (new ReflectionClass(CoreServiceProvider::class))->getFileName();
    $src = realpath(__DIR__.'/../../src');

    expect($src)->not->toBeFalse()
        ->and($file)->not->toBeFalse()
        ->and(realpath((string) $file))->toStartWith((string) $src);
});

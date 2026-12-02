<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Core;
use OpenTibbStack\Core\CoreServiceProvider;

it('registers the core service provider through package discovery', function (): void {
    $discovered = require base_path('bootstrap/cache/packages.php');

    expect($discovered)->toHaveKey('opentibbstack/core')
        ->and($discovered['opentibbstack/core']['providers'])->toContain(CoreServiceProvider::class)
        ->and(require base_path('bootstrap/providers.php'))->not->toContain(CoreServiceProvider::class);
});

it('boots the core service provider and resolves its bindings', function (): void {
    expect(app()->providerIsLoaded(CoreServiceProvider::class))->toBeTrue()
        ->and(app(Core::class))->toBeInstanceOf(Core::class)
        ->and(app(Core::class))->toBe(app(Core::class));
});

it('uses the landlord connection, on mysql, as the default', function (): void {
    expect(config('database.default'))->toBe('landlord')
        ->and(DB::connection()->getDriverName())->toBe('mysql');
});

it('runs its tests against the ots_testing mysql database', function (): void {
    expect(DB::connection()->getDatabaseName())->toBe('ots_testing')
        ->and(DB::scalar('select 1'))->toBe(1);
});

<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use OpenTibbStack\Core\CoreServiceProvider;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Spatie\Multitenancy\Models\Tenant as SpatieTenant;
use Spatie\Multitenancy\MultitenancyServiceProvider;

/*
 * The tenancy provider is registered, and its boot-time guards fail closed.
 *
 * The guards are exercised against a configuration repository built in the
 * test rather than by mutating the application's own, so a guard that throws
 * cannot leave the booted application in a half-configured state for the next
 * test in the file.
 */

/**
 * The configuration the provider expects, so each guard test can break exactly
 * one value.
 *
 * @param  array<string, mixed>  $overrides
 */
function tenancyConfig(array $overrides = []): Repository
{
    return new Repository(array_replace_recursive([
        'multitenancy' => [
            'landlord_database_connection_name' => 'landlord',
            'tenant_database_connection_name' => 'tenant',
            'tenant_model' => Tenant::class,
        ],
        'database' => [
            'connections' => [
                'landlord' => ['driver' => 'mysql', 'database' => 'ots_landlord'],
                'tenant' => ['driver' => 'mysql', 'database' => '', 'username' => '', 'password' => ''],
            ],
        ],
        // The migration lock store, which the provider's Redis guard requires in
        // every environment: the lock key is the store's prefix plus the lock
        // name, so a store that inherited cache.prefix would key the lock off
        // APP_NAME (task T8, RedisRequirements). The driver requirements for the
        // cache, session and queue are relaxed in testing, so they are not
        // needed here; RedisRequirementsTest covers them against production.
        'cache' => [
            'stores' => [
                'ots_locks' => ['driver' => 'redis', 'connection' => 'default', 'prefix' => ''],
            ],
        ],
        // The session guards of task T17. `same_site` is required in every
        // environment, because `none` makes the handoff's one CSRF-exempt POST
        // forgeable cross-site and a rule that only applied in production would be
        // a rule nobody meets until deployment day; `secure` is relaxed in
        // testing, like every driver requirement above, and `lifetime` is here
        // because the gate's idle limit may not outlive the store
        // (SessionConfigRules).
        'session' => [
            'same_site' => 'lax',
            'lifetime' => 1440,
        ],
        'ots' => [
            'central_domain' => 'ots.test',
        ],
    ], $overrides));
}

it('registers the tenancy provider through the core provider', function (): void {
    expect(app()->providerIsLoaded(CoreServiceProvider::class))->toBeTrue()
        ->and(app()->providerIsLoaded(TenancyServiceProvider::class))->toBeTrue();
});

it('loads the multitenancy package through package discovery', function (): void {
    $discovered = require base_path('bootstrap/cache/packages.php');

    expect($discovered)->toHaveKey('spatie/laravel-multitenancy')
        ->and(app()->providerIsLoaded(MultitenancyServiceProvider::class))->toBeTrue();
});

it('boots when both connections are named as OTS expects', function (): void {
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig());
})->throwsNoExceptions();

it('refuses to boot when a connection name falls back to the default', function (string $key): void {
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['multitenancy' => [$key => null]]));
})->with([
    'landlord_database_connection_name',
    'tenant_database_connection_name',
])->throws(RuntimeException::class);

it('refuses to boot when a named connection does not exist', function (): void {
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['database' => ['connections' => ['tenant' => null]]]));
})->throws(RuntimeException::class, 'Connection [tenant] is not configured');

it('refuses to register when the tenant connection carries a per-tenant value', function (string $key): void {
    // A database name, username or password here would be a shared fallback:
    // a tenant query made with no current tenant would connect to something
    // instead of failing.
    //
    // This is checked while the provider registers, not while it boots, and
    // task T5b moved it there on purpose. Spatie makes the tenant current
    // while the service providers boot, so by boot time the live configuration
    // may already hold a tenant's own values and a check against it would
    // report a correctly switched connection as a misconfigured one. Every
    // provider registers before any provider boots, so registration is the
    // last moment the template is guaranteed to be pristine.
    $container = new Container;

    $container->instance(
        ConfigContract::class,
        tenancyConfig(['database' => ['connections' => ['tenant' => [$key => 'shared']]]]),
    );

    (new TenancyServiceProvider($container))->register();
})->with(['database', 'username', 'password'])->throws(RuntimeException::class, 'must not configure');

it('captures the pristine template while registering', function (): void {
    // The snapshot is what reset() restores and what the boot-time check
    // reads, so it has to be the connection as config/database.php ships it.
    $template = app(TenantConnection::class)->template();

    expect($template)->toBe(config('database.connections.'.TenancyServiceProvider::CONNECTION))
        ->and($template['database'])->toBe('')
        ->and($template['username'])->toBe('')
        ->and($template['password'])->toBe('');
});

it('refuses to register when the tenant connection does not exist at all', function (): void {
    $container = new Container;

    $container->instance(ConfigContract::class, new Repository(['database' => ['connections' => []]]));

    (new TenancyServiceProvider($container))->register();
})->throws(RuntimeException::class, 'is not configured in config/database.php');

it('refuses to boot on a tenant model that is not the OTS one', function (mixed $model): void {
    // Everything that makes a tenant usable is on the OTS model: the landlord
    // connection, the state cast and the db_password cast. Spatie's own model
    // would resolve a row and report a database name while handing the
    // switch-tenant task the encrypted password as the password.
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['multitenancy' => ['tenant_model' => $model]]));
})->with([
    'spatie model' => [SpatieTenant::class],
    'unrelated class' => [stdClass::class],
    'not a class' => ['tenants'],
    'null' => [null],
])->throws(RuntimeException::class, 'multitenancy.tenant_model must be');

it('refuses to boot without a central domain', function (): void {
    // Without it no host resolves to a tenant, so every practice would see the
    // neutral not-found page and the platform would look empty rather than
    // misconfigured.
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['ots' => ['central_domain' => null]]));
})->throws(RuntimeException::class, CentralDomain::ENV_KEY);

it('refuses to boot on a central domain that is not one', function (mixed $domain): void {
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['ots' => ['central_domain' => $domain]]));
})->with([
    'empty' => '',
    'not a string' => 1,
    'padded' => ' ots.test',
    'uppercase' => 'OTS.test',
    'with a scheme' => 'http://ots.test',
    'with a port' => 'ots.test:8080',
    'with a path' => 'ots.test/',
    'leading dot' => '.ots.test',
    'trailing dot' => 'ots.test.',
    'single label' => 'localhost',
    'ip address' => '127.0.0.1',
])->throws(RuntimeException::class);

it('boots with no central host list, which means the central domain alone', function (): void {
    // The shipped default, and what every environment holds today (task T8).
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig());
})->throwsNoExceptions();

it('boots on a list of central hosts', function (string $hosts): void {
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['ots' => ['central_hosts' => $hosts]]));
})->with([
    'the central domain alone, spelled out' => 'ots.test',
    'a reserved host under it' => 'auth.ots.test,ots.test',
    'the sign-in host and the portal' => 'auth.ots.test,ots.test,my.ots.test',
    'a host outside the central domain' => 'auth.opentibbstack.com,ots.test',
])->throwsNoExceptions();

it('refuses to boot on a central host list that is not one', function (mixed $hosts): void {
    // A central host a practice could also hold is a host where the gate's two
    // branches disagree about who a request belongs to, so the list fails closed
    // in the same shape as the central domain above.
    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['ots' => ['central_hosts' => $hosts]]));
})->with([
    'empty' => '',
    'only separators' => ',,',
    'not a string' => 1,
    'padded after the comma' => 'ots.test, auth.ots.test',
    'uppercase' => 'OTS.TEST',
    'with a port' => 'ots.test:8080',
    'with a trailing dot' => 'ots.test.',
    'with a scheme' => 'https://ots.test',
    'single label' => 'localhost',
    'repeated' => 'ots.test,ots.test',
    'a label no practice is stopped from holding' => 'login2.ots.test',
    'a label a practice may already hold' => 'demo.ots.test',
])->throws(RuntimeException::class, CentralHosts::ENV_KEY);

it('boots on a subclass of the OTS tenant model', function (): void {
    // Published models are extendable public API (decision 0014 section 1).
    $subclass = new class extends Tenant {};

    $provider = new TenancyServiceProvider(app());

    $provider->boot(tenancyConfig(['multitenancy' => ['tenant_model' => $subclass::class]]));
})->throwsNoExceptions();

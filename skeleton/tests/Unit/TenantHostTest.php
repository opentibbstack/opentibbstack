<?php

declare(strict_types=1);

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\TenantHost;

/*
 * A practice's own address, built (Phase 2 deliverable 3, decision 0024, task
 * T10).
 *
 * A unit test with no application and no database: the model is filled in memory
 * and never saved, because what is under test is a string, and a string that
 * needed a connection to build would be a string the handoff could not build on a
 * host that cannot reach one.
 */

/**
 * One practice, in memory.
 */
function t10HostTenant(string $subdomain, int $id = 7): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'id' => $id,
        'name' => 'Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_t_'.$id,
        'db_username' => 'ots_t_'.$id,
        'state' => TenantState::Active,
    ]);

    return $tenant;
}

it('builds the host a practice is reached at', function (): void {
    $domain = CentralDomain::fromConfigValue('ots.test');

    expect(TenantHost::hostFor(t10HostTenant('demo'), $domain))->toBe('demo.ots.test');
});

it('always builds https, whatever the request was', function (): void {
    // The literal scheme, never the request's. There is no legitimate http
    // handoff: the token crosses two hosts in a form body. The same call
    // decision 0021 section 3 made for the passkey origin.
    $domain = CentralDomain::fromConfigValue('ots.test');

    expect(TenantHost::originFor(t10HostTenant('demo'), $domain))->toBe('https://demo.ots.test')
        ->and(TenantHost::originForHost('auth.ots.test'))->toBe('https://auth.ots.test')
        ->and(TenantHost::SCHEME)->toBe('https://');
});

it('carries no port and no path', function (): void {
    // CentralHosts refuses a central host with a port, and nothing here adds
    // one. The paths are the application's own routes, which core does not know.
    $domain = CentralDomain::fromConfigValue('ots.test');

    $origin = TenantHost::originFor(t10HostTenant('demo'), $domain);

    expect($origin)->not->toContain(':8443')
        ->and(substr_count($origin, '/'))->toBe(2);
});

it('refuses a row whose subdomain is not a legal label', function (string $subdomain): void {
    // Checked at creation and re-checked here: this concatenates a value from a
    // database row into a URL a browser is told to go to.
    $domain = CentralDomain::fromConfigValue('ots.test');

    expect(static fn (): string => TenantHost::hostFor(t10HostTenant($subdomain), $domain))
        ->toThrow(RuntimeException::class);
})->with([
    'empty' => [''],
    'a dot' => ['a.b'],
    'a slash' => ['a/b'],
    'upper case' => ['Demo'],
    'a leading hyphen' => ['-demo'],
    'whitespace' => ['de mo'],
]);

it('names the practice by id and never by name when it refuses', function (): void {
    // Decision 0015: a tenant is identified by id or subdomain in every message
    // a human or a log file might read.
    $domain = CentralDomain::fromConfigValue('ots.test');

    try {
        TenantHost::hostFor(t10HostTenant('a.b', id: 41), $domain);

        expect(false)->toBeTrue('the call should have thrown');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('[41]')
            ->and($exception->getMessage())->not->toContain('Practice a.b');
    }
});

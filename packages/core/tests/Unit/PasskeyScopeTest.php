<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PasskeyScope;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\CentralHosts;

/*
 * Whether this installation may serve passkeys, decided at boot (Phase 2
 * deliverable 5, decision 0021 section 3, task T13).
 *
 * No application, no database and no request: the rule is about operator
 * configuration, so it is checked here the way `CentralHostsTest` checks the host
 * list, and the request path is covered by the feature tests.
 *
 * Four refusals and their reasons are in the class. What this file adds is that
 * each of them is really refused, that each message names the key and the
 * environment variable an operator would change, and that nothing else is.
 */

/**
 * The hosts, built the way the application builds them.
 */
function t13Hosts(?string $value, string $domain = 'ots.test'): CentralHosts
{
    return CentralHosts::fromConfigValue($value, CentralDomain::fromConfigValue($domain));
}

function t13Domain(string $domain = 'ots.test'): CentralDomain
{
    return CentralDomain::fromConfigValue($domain);
}

/**
 * The refusal a value produces, or null when it is accepted.
 */
function t13Refusal(mixed $value, ?string $hosts = null, string $domain = 'ots.test'): ?string
{
    try {
        PasskeyScope::assertUsable($value, t13Hosts($hosts, $domain), t13Domain($domain));

        return null;
    } catch (RuntimeException $exception) {
        return $exception->getMessage();
    }
}

it('accepts an unset value, which is the shipped default and means off', function (): void {
    // Unlike SESSION_DOMAIN, where unset is the only safe value, here unset and
    // false are the same statement.
    expect(t13Refusal(null))->toBeNull();
});

it('accepts false, whatever the canonical host is', function (): void {
    // Off is off: none of the host rules apply, because no ceremony can run.
    expect(t13Refusal(false))->toBeNull()
        ->and(t13Refusal(false, 'ots.test'))->toBeNull()
        ->and(t13Refusal(false, 'sign-in.example.test'))->toBeNull();
});

it('accepts true with a dedicated central host', function (): void {
    expect(t13Refusal(true, 'auth.ots.test,ots.test'))->toBeNull()
        // A host outside the tenant domain space entirely is fine too: no
        // practice can sit there at all.
        ->and(t13Refusal(true, 'sign-in.example.test'))->toBeNull();
});

it('refuses a value that is not a boolean', function (mixed $value): void {
    // Laravel's env() casts only true, false, (true), (false), empty and null, so
    // OTS_PASSKEYS=1 arrives as the string "1" and is true by accident. A feature
    // switched on by a typo is not a feature anybody chose.
    $refusal = t13Refusal($value, 'auth.ots.test,ots.test');

    expect($refusal)->toBeString()
        ->and($refusal)->toContain('is not a boolean')
        ->and($refusal)->toContain(PasskeyScope::CONFIG_KEY)
        ->and($refusal)->toContain(PasskeyScope::ENV_KEY);
})->with([
    'the string one' => ['1'],
    'the string zero' => ['0'],
    'yes' => ['yes'],
    'on' => ['on'],
    'an integer' => [1],
    'an array' => [['true']],
    'a float' => [1.0],
]);

it('refuses passkeys on the tenant domain space', function (): void {
    // A relying-party ID is matched by domain suffix, so a credential registered
    // for the domain space can be presented on every practice subdomain under it,
    // and the central second factor would be reusable on a practice hostname.
    $refusal = t13Refusal(true, 'ots.test');

    expect($refusal)->toBeString()
        ->and($refusal)->toContain('tenant domain space')
        ->and($refusal)->toContain('domain suffix')
        ->and($refusal)->toContain('OTS_CENTRAL_HOSTS')
        ->and($refusal)->toContain(PasskeyScope::CONFIG_KEY)
        ->and($refusal)->toContain(PasskeyScope::ENV_KEY);
});

it('refuses passkeys on the tenant domain space even when it is not the only host', function (): void {
    // The *first* entry is the canonical one, and that is what a relying-party ID
    // is taken from: a dedicated host later in the list does not help.
    expect(t13Refusal(true, 'ots.test,auth.ots.test'))->toContain('tenant domain space');
});

it('never gets an IP literal, because the host list refuses one first', function (string $host): void {
    // A relying-party ID must be a domain name, and an IP literal never reaches
    // PasskeyScope: CentralHosts refuses every spelling of one as an entry, before
    // the list exists. So the refusal is asserted where it really happens, and
    // PasskeyScope's own IP branch is the second lock on the same door — a
    // fail-closed guard for a list built some other way, in the shape
    // RouteDeclarations and its middleware already use. It is unreachable today
    // and is deliberately kept.
    expect(static fn (): CentralHosts => t13Hosts($host, 'example.test'))
        ->toThrow(RuntimeException::class);
})->with([
    'IPv4' => ['127.0.0.1'],
    'another IPv4' => ['10.0.0.5'],
    'IPv6' => ['::1'],
    'IPv6 in brackets' => ['[::1]'],
]);

it('leaves the port rule to the host list, which refuses one outright', function (): void {
    // PasskeyScope does not re-check for a port, because CentralHosts never lets
    // one through: an entry that is not already a normalised Host header is
    // refused rather than repaired. The consequence is a stated limit — an
    // installation serving HTTPS on a port other than 443 cannot use passkeys,
    // because the browser's origin would carry the port and would not match the
    // configured one.
    expect(static fn (): CentralHosts => t13Hosts('auth.ots.test:8443'))
        ->toThrow(RuntimeException::class);
});

it('names its configuration key and environment variable in one place', function (): void {
    expect(PasskeyScope::CONFIG_KEY)->toBe('ots.passkeys')
        ->and(PasskeyScope::ENV_KEY)->toBe('OTS_PASSKEYS');
});

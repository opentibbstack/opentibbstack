<?php

declare(strict_types=1);

use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\HandoffHosts;

/*
 * Which central hosts the handoff can run from (Phase 2 deliverable 3, decision
 * 0024 sections 4 and 5, task T10).
 *
 * A unit test with no application: the class reads a configured list and a
 * configured domain and nothing else, which is what lets the rule be read here
 * rather than inferred from a redirect.
 */

/**
 * The class under test, over a configured list.
 */
function t10Hosts(?string $configured, string $domain = 'ots.test'): HandoffHosts
{
    $central = CentralDomain::fromConfigValue($domain);

    return new HandoffHosts(CentralHosts::fromConfigValue($configured, $central), $central);
}

it('permits the tenant domain space itself', function (): void {
    // The shipped default: unset means the tenant domain space is the only
    // central host, and it is same-site with every practice under it.
    expect(t10Hosts(null)->permits('ots.test'))->toBeTrue();
});

it('permits a central host that sits under the tenant domain space', function (): void {
    // `auth` is reserved, so no practice can hold it.
    expect(t10Hosts('auth.ots.test,ots.test')->permits('auth.ots.test'))->toBeTrue();
});

it('refuses a central host outside the tenant domain space', function (): void {
    // CentralHosts accepts the entry on purpose — no tenant can sit there — and
    // the handoff still cannot run from it, because the one cross-host POST
    // would carry no practice cookie under SameSite=Lax.
    $hosts = t10Hosts('other.test,ots.test');

    expect($hosts->permits('other.test'))->toBeFalse()
        ->and($hosts->permits('ots.test'))->toBeTrue();
});

it('refuses a host that merely ends in the same characters', function (): void {
    // The dot is part of the comparison. Without it `notots.test` would read as
    // under `ots.test`, which is the classic way a suffix check becomes a hole.
    expect(t10Hosts('notots.test,ots.test')->permits('notots.test'))->toBeFalse();
});

it('refuses a host nobody configured, however it is spelt', function (string $host): void {
    // Both halves are required: a host the platform does not serve centrally is
    // refused before the suffix test is reached.
    expect(t10Hosts(null)->permits($host))->toBeFalse();
})->with([
    'a practice host' => ['demo.ots.test'],
    'an unknown host' => ['nope.test'],
    'empty' => [''],
]);

it('refuses a same-site host on another registrable domain, and that is deliberate', function (): void {
    // A browser would call `auth.example.test` and `demo.example.test` same-site,
    // so the POST would work there. Deciding that correctly needs a public suffix
    // list, which is a dependency, a data file that goes stale and a new way for
    // the application to refuse to start. The check is conservative in the safe
    // direction instead: every host it permits really is same-site with every
    // practice.
    $hosts = t10Hosts('auth.example.test,ots.test');

    expect($hosts->permits('auth.example.test'))->toBeFalse();
});

it('sends a browser back to the central host it came from', function (): void {
    // A central session cookie is host-only, so somebody signed in on one central
    // host has no session on another.
    $hosts = t10Hosts('auth.ots.test,ots.test');

    expect($hosts->resolveCentralHost('ots.test'))->toBe('ots.test');
});

it('normalises the candidate the one way the host gate does', function (string $candidate): void {
    // So that a spelling a list holds only in normalised form cannot slip past
    // it, in either direction.
    expect(t10Hosts('auth.ots.test,ots.test')->resolveCentralHost($candidate))->toBe('auth.ots.test');
})->with([
    'upper case' => ['AUTH.OTS.TEST'],
    'a trailing dot' => ['auth.ots.test.'],
    'a port' => ['auth.ots.test:8443'],
]);

it('falls back to the canonical host rather than redirecting anywhere else', function (?string $candidate): void {
    // The open-redirect check. An attacker who puts their own host in the query
    // gets the platform's own sign-in host back.
    expect(t10Hosts('auth.ots.test,ots.test')->resolveCentralHost($candidate))->toBe('auth.ots.test');
})->with([
    'nothing at all' => [null],
    'empty' => [''],
    'an attacker host' => ['evil.test'],
    'an attacker host dressed as a subdomain' => ['ots.test.evil.test'],
    'a practice host' => ['demo.ots.test'],
    'a scheme and a host' => ['https://evil.test'],
    'a protocol-relative host' => ['//evil.test'],
]);

it('falls back to a configured central host that cannot hand off only by refusing it', function (): void {
    // `other.test` is central and cannot hand off, so it is not a redirect
    // target either — the fallback is the canonical host, which can.
    $hosts = t10Hosts('ots.test,other.test');

    expect($hosts->resolveCentralHost('other.test'))->toBe('ots.test')
        ->and($hosts->canonicalPermits())->toBeTrue();
});

it('says when the canonical host cannot hand off at all', function (): void {
    // A platform whose canonical host sits outside the tenant domain space has
    // nowhere safe to fall back to, and the issue leg refuses rather than
    // minting a token nobody can spend.
    expect(t10Hosts('other.test,ots.test')->canonicalPermits())->toBeFalse();
});

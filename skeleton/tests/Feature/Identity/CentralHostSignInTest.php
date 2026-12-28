<?php

declare(strict_types=1);

use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;

/*
 * The sign-in screen is a central surface, and only a central one (Phase 2
 * deliverable 3, decision 0003, task T9).
 *
 * The screen is reachable with no identity, which makes its host rule the only
 * thing standing between a cross-practice surface and a practice's own
 * hostname. `ots.public` could not have carried it: that declaration enforces
 * nothing at all, "and that is its whole job". `ots.central:guest` is the
 * central host rule with the identity requirement lifted.
 *
 * ## What is proved, and what cannot be
 *
 * Every refusal here must be the neutral not-found page, byte for byte, whether
 * the host is a practice or a host the platform has never heard of. A different
 * answer per cause is an oracle: a 419 on a practice host where an unknown host
 * gives a 404 tells a stranger that the subdomain belongs to the platform.
 *
 * That 419 was real until this task. Laravel's CSRF middleware,
 * `PreventRequestForgery`, is not in the framework's middleware priority list,
 * and `SortedMiddleware` only reorders entries that are in it — so with the
 * access declarations appended after `SubstituteBindings`, CSRF answered first.
 * `bootstrap/app.php` now puts `CentralRoute` and `RequirePermission` ahead of
 * it, and `MiddlewareOrderTest` pins that.
 *
 * **No test here can see a 419.** `PreventRequestForgery::handle()` returns
 * early on `runningUnitTests()`, so CSRF never fires under the Pest runner at
 * all. What these tests prove is that the host rule answers the POSTs before any
 * handler, with the same bytes as a GET; the ordering itself is pinned by
 * MiddlewareOrderTest, which reads the priority list rather than a response.
 */

uses(RollsBackLandlordRows::class, StampsSessions::class);

/**
 * One practice, as a landlord row. No database behind it: nothing in this file
 * reaches a handler, so nothing connects to one.
 */
function t9Practice(string $subdomain = 'signinhost'): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_tenant_'.$subdomain,
        'db_username' => 'ots_t_'.$subdomain,
        'db_password' => 'tenant-db-password-'.$subdomain,
        'state' => TenantState::Active,
    ]);

    $tenant->save();

    return $tenant;
}

it('serves the sign-in screen on the central host', function (): void {
    $this->get('http://ots.test/sign-in')->assertOk()->assertSee('Sign in');
});

it('answers every sign-in route with the neutral page on a practice host', function (
    string $method,
    string $path,
): void {
    t9Practice();

    $response = $this->call($method, 'http://signinhost.ots.test'.$path);

    $response->assertNotFound()
        ->assertSee('This address does not exist', escape: false)
        // Not the form, and not a hint that the path exists elsewhere.
        ->assertDontSee('Sign in')
        ->assertDontSee('_token');
})->with([
    'GET /sign-in' => ['GET', '/sign-in'],
    'POST /sign-in' => ['POST', '/sign-in'],
    'POST /sign-out' => ['POST', '/sign-out'],
]);

it('answers a sign-in route the same way on a practice host and on an unknown host', function (
    string $method,
    string $path,
): void {
    t9Practice();

    $practice = $this->call($method, 'http://signinhost.ots.test'.$path);
    $unknown = $this->call($method, 'http://nosuchpractice.ots.test'.$path);
    $outside = $this->call($method, 'http://somewhere.example.invalid'.$path);

    // Byte for byte. One of these is refused by the host gate before routing and
    // two by the access declaration after it, and a stranger cannot tell which.
    expect($practice->getContent())->toBe($unknown->getContent())
        ->and($practice->getContent())->toBe($outside->getContent())
        ->and($practice->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($practice->getStatusCode())->toBe($outside->getStatusCode());
})->with([
    'GET /sign-in' => ['GET', '/sign-in'],
    'POST /sign-in' => ['POST', '/sign-in'],
    'POST /sign-out' => ['POST', '/sign-out'],
]);

it('does not redirect an anonymous central route to sign-in on a practice host', function (): void {
    t9Practice();

    // The reason the practice check inside CentralRoute runs before the identity
    // check: a redirect here would tell a stranger that this subdomain resolves
    // to a practice, which is exactly what the neutral page exists to withhold.
    $this->get('http://signinhost.ots.test/sign-in')->assertNotFound();
});

it('refuses the sign-in route on a practice host for a signed-in person too', function (): void {
    t9Practice();

    $identity = app(CreateIdentity::class)->create('host@example.invalid', AccountType::PracticeUser);

    // Stamped, so that what refuses is the host rule and not task T17's session
    // gate — the answer is the same either way, and a test that could not tell
    // them apart would stop proving the thing it is named after.
    $this->signedInWithStamps($identity)
        ->get('http://signinhost.ots.test/sign-in')
        ->assertNotFound();
});

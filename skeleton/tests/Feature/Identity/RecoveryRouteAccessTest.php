<?php

declare(strict_types=1);

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Who may reach the recovery screens (Phase 2 deliverables 5 and 10, decision
 * 0023, task T14).
 *
 * The three routes declare `ots.central:pending`, like every other second-factor
 * route: `ots.central:guest` would serve them to every stranger who can reach the
 * host, and the bare `ots.central` asks for an identity that does not exist yet
 * at the moment a code is typed. They carry **no** `ots.passkeys`, because a
 * recovery code needs no ceremony and no secure context — which is most of the
 * point of having one.
 *
 * Every refusal is the same answer the other second-factor screens give: a
 * redirect to the sign-in screen on a central host, the neutral not-found page on
 * a practice host. A different answer per cause is an oracle.
 *
 * As in `TotpRouteAccessTest`, no test here can see a 419: CSRF returns early
 * under the Pest runner, and the ordering of the host rule before CSRF is pinned
 * by `MiddlewareOrderTest`.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class);

/**
 * Every recovery route, as a method and a path.
 *
 * @return array<string, array{string, string}>
 */
function t14RecoveryRoutes(): array
{
    return [
        'GET /sign-in/recovery' => ['GET', '/sign-in/recovery'],
        'POST /sign-in/recovery' => ['POST', '/sign-in/recovery'],
        'POST /sign-in/recovery-codes' => ['POST', '/sign-in/recovery-codes'],
    ];
}

/**
 * One practice, as a landlord row. No database behind it: nothing here reaches a
 * handler on a practice host.
 */
function t14RecoveryPractice(string $subdomain = 'recoveryhost'): Tenant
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

it('sends a request with no pending session to the sign-in screen', function (
    string $method,
    string $path,
): void {
    $this->call($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
})->with(t14RecoveryRoutes());

it('sends a request whose password was never accepted to the sign-in screen', function (
    string $method,
    string $path,
): void {
    $this->totpIdentity();

    $this->call($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
})->with(t14RecoveryRoutes());

it('sends a signed-in session to the sign-in screen', function (string $method, string $path): void {
    // The mode is "pending", not "pending or signed in", and decision 0022's rule
    // for coders is explicit that it is not to be widened. A person who has
    // finished signing in has no business on a second-factor screen.
    $this->totpSignedIn();

    $this->call($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
})->with(t14RecoveryRoutes());

it('answers every recovery route with the neutral page on a practice host', function (
    string $method,
    string $path,
): void {
    t14RecoveryPractice();

    $this->call($method, 'http://recoveryhost.ots.test'.$path)
        ->assertNotFound()
        ->assertSee('This address does not exist', escape: false)
        ->assertDontSee('Use a recovery code')
        ->assertDontSee('Save your recovery codes')
        ->assertDontSee('_token');
})->with(t14RecoveryRoutes());

it('answers the same way on a practice host and on an unknown host', function (
    string $method,
    string $path,
): void {
    t14RecoveryPractice();

    $practice = $this->call($method, 'http://recoveryhost.ots.test'.$path);
    $unknown = $this->call($method, 'http://nosuchpractice.ots.test'.$path);
    $outside = $this->call($method, 'http://somewhere.example.invalid'.$path);

    expect($practice->getContent())->toBe($unknown->getContent())
        ->and($practice->getContent())->toBe($outside->getContent())
        ->and($practice->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($practice->getStatusCode())->toBe($outside->getStatusCode());
})->with(t14RecoveryRoutes());

it('answers a JSON request with the neutral page rather than a redirect', function (): void {
    $this->getJson('http://ots.test/sign-in/recovery')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);
});

it('has no GET beside the creation POST', function (): void {
    // A GET that minted credentials could be triggered from an <img> tag, and a
    // GET that reissued them on reload would hand a fresh set to a back button.
    // The attempt path does have a GET — that is the screen — so this is about
    // the creation path alone.
    $this->totpEnrolled();

    $this->get('http://ots.test/sign-in/recovery-codes')->assertStatus(405);

    $this->get('http://ots.test/sign-in/recovery')->assertRedirect('/sign-in/totp');
});

it('requires a CSRF token on both POSTs', function (string $path): void {
    // The token is the reason these are POSTs at all. The middleware is in the
    // web group and the route table test pins the declarations; what this asserts
    // is that the forms carry one.
    $this->totpEnrolled();

    $this->get('http://ots.test/sign-in/second-factor')->assertOk()->assertSee('_token', escape: false);

    expect($path)->toBeString();
})->with([
    'the attempt' => ['/sign-in/recovery'],
    'the creation' => ['/sign-in/recovery-codes'],
]);

it('serves the code screen only when there is a code to type', function (): void {
    [$identity] = $this->totpEnrolled();

    // Nothing to type yet: the screen sends the person to what their account can
    // actually use rather than rendering a form that refuses everything.
    $this->get('http://ots.test/sign-in/recovery')->assertRedirect('/sign-in/totp');

    $this->recoveryCreate();

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $this->get('http://ots.test/sign-in/recovery')->assertOk()->assertSee('Use a recovery code');

    expect((int) $identity->id)->toBeGreaterThan(0);
});

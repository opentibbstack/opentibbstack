<?php

declare(strict_types=1);

use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Who may reach the passkey screens, and what a disabled installation answers
 * (Phase 2 deliverables 5 and 10, decisions 0003, 0004 and 0021, task T13).
 *
 * The routes declare `ots.central:pending` and carry `ots.passkeys`, which is not
 * an access declaration: it answers the neutral not-found page when passkeys are
 * switched off. The routes are registered either way, so the pinned route table
 * is the same in every environment and "the route does not exist here" is never a
 * different answer from "the route refuses here".
 *
 * The ordering matters as much as the answers: `ots.passkeys` must never answer
 * ahead of the host rule, or a practice subdomain and an installation with
 * passkeys off would take different code paths to the same page — and any later
 * change to either would turn that into an oracle. `MiddlewareOrderTest` pins the
 * order from the priority list; this file pins the bytes.
 *
 * As in `CentralHostSignInTest`, **no test here can see a 419**: CSRF returns
 * early under the Pest runner.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

/**
 * Every passkey route, as a method and a path.
 *
 * @return array<string, array{string, string}>
 */
function t13Routes(): array
{
    return [
        'GET /sign-in/passkey/enrol' => ['GET', '/sign-in/passkey/enrol'],
        'POST /sign-in/passkey/enrol' => ['POST', '/sign-in/passkey/enrol'],
        'GET /sign-in/passkey' => ['GET', '/sign-in/passkey'],
        'POST /sign-in/passkey' => ['POST', '/sign-in/passkey'],
    ];
}

/**
 * One practice, as a landlord row. Nothing here reaches a handler on a practice
 * host, so nothing connects to a tenant database.
 */
function t13Practice(string $subdomain = 'passkeyhost'): Tenant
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

it('sends a request with no pending session to the sign-in screen', function (string $method, string $path): void {
    $this->enablePasskeys();

    $this->call($method, self::PASSKEY_ORIGIN.$path)->assertRedirect('/sign-in');
})->with(t13Routes());

it('sends a stale pending session to the sign-in screen', function (string $method, string $path): void {
    $this->enablePasskeys();

    $this->totpIdentity();
    $this->passkeySignIn();

    // The ten-minute window is applied in PendingSecondFactor and read through
    // activeIdentityId(), so every passkey route inherits it without saying so.
    $this->travel(PendingSecondFactor::WINDOW_SECONDS + 1)->seconds();

    $this->call($method, self::PASSKEY_ORIGIN.$path)->assertRedirect('/sign-in');
})->with(t13Routes());

it('answers the neutral page when passkeys are off, even to a valid pending session', function (
    string $method,
    string $path,
): void {
    $this->enablePasskeys(false);

    $this->totpIdentity();
    $this->passkeySignIn();

    $this->call($method, self::PASSKEY_ORIGIN.$path)
        ->assertNotFound()
        ->assertSee('This address does not exist', escape: false)
        // Never "passkeys are switched off here", which is a fact about the
        // deployment handed to anybody who can reach the host.
        ->assertDontSee('passkey', escape: false)
        ->assertDontSee('Add a passkey')
        ->assertDontSee('_token');
})->with(t13Routes());

it('answers a passkeys-off route exactly as an unknown host does', function (
    string $method,
    string $path,
): void {
    $this->enablePasskeys(false);

    $this->totpIdentity();
    $this->passkeySignIn();

    $off = $this->call($method, self::PASSKEY_ORIGIN.$path);

    // The comparison that matters, and not against an unregistered path: an
    // unregistered path on a central host is answered by Laravel's own 404 page,
    // while every refusal OTS makes is the neutral page. What must be
    // indistinguishable is "passkeys are off on this platform" from "this host is
    // not ours at all" — the host gate's answer, byte for byte.
    $unknownHost = $this->call($method, 'http://nosuchpractice.ots.test'.$path);

    expect($off->getStatusCode())->toBe(404)
        ->and($off->getStatusCode())->toBe($unknownHost->getStatusCode())
        ->and($off->getContent())->toBe($unknownHost->getContent());
})->with(t13Routes());

it('answers the neutral page on a practice host, before the passkey check', function (
    string $method,
    string $path,
): void {
    // Passkeys **on**, so the only thing that can refuse here is the host rule.
    // If `ots.passkeys` ran first this would still be a 404 today, which is why
    // the ordering is pinned in MiddlewareOrderTest as well: the two must not be
    // able to drift apart.
    $this->enablePasskeys();

    t13Practice();

    $this->call($method, 'http://passkeyhost.ots.test'.$path)
        ->assertNotFound()
        ->assertSee('This address does not exist', escape: false)
        ->assertDontSee('Add a passkey')
        ->assertDontSee('Use your passkey')
        ->assertDontSee('_token');
})->with(t13Routes());

it('answers the same way on a practice host whether passkeys are on or off', function (
    string $method,
    string $path,
): void {
    t13Practice();

    $this->enablePasskeys();
    $on = $this->call($method, 'http://passkeyhost.ots.test'.$path);

    $this->enablePasskeys(false);
    $off = $this->call($method, 'http://passkeyhost.ots.test'.$path);

    $unknown = $this->call($method, 'http://nosuchpractice.ots.test'.$path);

    // Three answers, one page. This is the property the ordering exists for.
    expect($on->getContent())->toBe($off->getContent())
        ->and($on->getContent())->toBe($unknown->getContent())
        ->and($on->getStatusCode())->toBe($off->getStatusCode())
        ->and($on->getStatusCode())->toBe($unknown->getStatusCode());
})->with(t13Routes());

it('does not redirect a pending session to sign-in on a practice host', function (): void {
    $this->enablePasskeys();

    t13Practice();

    $this->totpIdentity();
    $this->passkeySignIn();

    // The practice check inside CentralRoute runs before the mode check, and this
    // is why: a redirect here would tell a stranger that this subdomain resolves
    // to a practice.
    $this->get('http://passkeyhost.ots.test/sign-in/passkey/enrol')->assertNotFound();
});

it('answers a JSON request with the neutral page rather than a redirect', function (): void {
    $this->enablePasskeys();

    // A redirect to an HTML form is not an answer a fetch() can use, and 401 would
    // be a second shape of refusal for a case the neutral page already covers.
    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', ['response' => '{}'])
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);
});

it('never admits a patient or a third-party account, because neither can be pending', function (
    AccountType $type,
): void {
    $this->enablePasskeys();

    // There is no second account-type check in task T13, deliberately:
    // VerifyCredentials::maySignIn() decides who may sign in, in one place
    // (decision 0004), and refuses these two before the pending state is stored.
    $this->totpIdentity($type->value, $type);

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => $type->value.'@example.invalid',
        'password' => self::PASSWORD,
    ])->assertStatus(422);

    expect(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();

    foreach (t13Routes() as [$method, $path]) {
        $this->call($method, self::PASSKEY_ORIGIN.$path)->assertRedirect('/sign-in');
    }
})->with([
    'patient' => [AccountType::Patient],
    'third party' => [AccountType::ThirdParty],
]);

it('clears the challenge and both marks on sign-out', function (): void {
    $this->enablePasskeys();

    [$identityId] = $this->passkeyEnrolled();

    expect(session()->get(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBe($identityId);

    $this->post(self::PASSKEY_ORIGIN.'/sign-out')->assertRedirect('/sign-in');

    expect(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::PASSKEY_CHALLENGE_KEY))->toBeFalse();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertRedirect('/sign-in');
});

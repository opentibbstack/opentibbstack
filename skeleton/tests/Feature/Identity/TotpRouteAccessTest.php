<?php

declare(strict_types=1);

use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * Who may reach the second-factor screens (Phase 2 deliverables 5 and 10,
 * decisions 0003 and 0004, task T12).
 *
 * The screens declare `ots.central:pending`, which is the central host rule
 * admitting a session that holds a verified password and nothing further.
 * `ots.central:guest` would have served them to every stranger who can reach the
 * host; the bare `ots.central` asks for an identity that nothing creates before
 * task T14.
 *
 * Every refusal here must be the same answer as the one task T9's screens give:
 * a redirect to the sign-in screen on a central host, and the neutral not-found
 * page on a practice host. A different answer per cause is an oracle — a redirect
 * on a practice subdomain would tell a stranger that the subdomain belongs to the
 * platform.
 *
 * As in `CentralHostSignInTest`, **no test here can see a 419**: CSRF returns
 * early under the Pest runner. The ordering of the host rule before CSRF is
 * pinned by `MiddlewareOrderTest`, which reads the priority list rather than a
 * response.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, StampsSessions::class);

/**
 * Every second-factor route, as a method and a path.
 *
 * @return array<string, array{string, string}>
 */
function t12Routes(): array
{
    return [
        'GET /sign-in/totp/enrol' => ['GET', '/sign-in/totp/enrol'],
        'POST /sign-in/totp/enrol' => ['POST', '/sign-in/totp/enrol'],
        'GET /sign-in/totp' => ['GET', '/sign-in/totp'],
        'POST /sign-in/totp' => ['POST', '/sign-in/totp'],
    ];
}

/**
 * One practice, as a landlord row. No database behind it: nothing in this file
 * reaches a handler on a practice host, so nothing connects to one.
 */
function t12Practice(string $subdomain = 'totphost'): Tenant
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
})->with(t12Routes());

it('sends a request whose password was never accepted to the sign-in screen', function (
    string $method,
    string $path,
): void {
    // An identity exists and has a password. What is missing is the pending state,
    // which only an accepted password writes.
    $this->totpIdentity();

    $this->call($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
})->with(t12Routes());

it('sends a signed-in session with no pending state to the sign-in screen', function (
    string $method,
    string $path,
): void {
    // Signing in without the flow is the only way to be signed in during tasks T9
    // and T12, which is the point of both: the flow itself stops short of the
    // guard. The mode is deliberately not "pending **or** signed in" — a route
    // that admitted both would be a route whose rule changed meaning the day
    // something signs people in.
    //
    // The stamps are task T17's: a signed-in session without them is one the
    // session gate ends, and this test is about `ots.central:pending` refusing a
    // session that is signed in rather than about the gate.
    $identity = $this->totpIdentity();

    $this->signedInWithStamps($identity)->call($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
})->with(t12Routes());

it('answers every second-factor route with the neutral page on a practice host', function (
    string $method,
    string $path,
): void {
    t12Practice();

    $this->call($method, 'http://totphost.ots.test'.$path)
        ->assertNotFound()
        ->assertSee('This address does not exist', escape: false)
        ->assertDontSee('Enter your code')
        ->assertDontSee('Set up your authenticator')
        ->assertDontSee('_token');
})->with(t12Routes());

it('answers the same way on a practice host and on an unknown host', function (
    string $method,
    string $path,
): void {
    t12Practice();

    $practice = $this->call($method, 'http://totphost.ots.test'.$path);
    $unknown = $this->call($method, 'http://nosuchpractice.ots.test'.$path);
    $outside = $this->call($method, 'http://somewhere.example.invalid'.$path);

    // Byte for byte. One of these is refused by the host gate before routing and
    // two by the access declaration after it, and a stranger cannot tell which.
    expect($practice->getContent())->toBe($unknown->getContent())
        ->and($practice->getContent())->toBe($outside->getContent())
        ->and($practice->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($practice->getStatusCode())->toBe($outside->getStatusCode());
})->with(t12Routes());

it('does not redirect a pending session to sign-in on a practice host', function (): void {
    t12Practice();

    $this->totpPendingIdentity();

    // The practice check inside CentralRoute runs before the mode check, and this
    // is why: a redirect here would tell a stranger that this subdomain resolves
    // to a practice.
    $this->get('http://totphost.ots.test/sign-in/totp/enrol')->assertNotFound();
});

it('answers a JSON request with the neutral page rather than a redirect', function (): void {
    // A redirect to an HTML form is not an answer an API client can use, and 401
    // would be a second shape of refusal for a case the neutral page covers.
    $this->getJson('http://ots.test/sign-in/totp')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);
});

it('never admits a patient or a third-party account, because neither can be pending', function (
    AccountType $type,
): void {
    // There is no second account-type check in task T12, and that is deliberate:
    // `VerifyCredentials::maySignIn()` decides who may sign in, in one place
    // (decision 0004), and it refuses these two **before** the pending state is
    // stored. A screen that required a pending state therefore cannot be reached
    // by either, and the refusal is identical to a stranger's.
    $this->totpIdentity($type->value, $type);

    $this->post('http://ots.test/sign-in', [
        'email' => $type->value.'@example.invalid',
        'password' => 'correct horse battery',
    ])->assertStatus(422);

    expect(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();

    foreach (t12Routes() as [$method, $path]) {
        $this->call($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
    }
})->with([
    'patient' => [AccountType::Patient],
    'third party' => [AccountType::ThirdParty],
]);

it('clears both session marks on sign-out, from either screen', function (): void {
    [$identity] = $this->totpEnrolled();

    expect(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe((int) $identity->id)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeInt();

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();

    // And the screens are shut again.
    $this->get('http://ots.test/sign-in/totp')->assertRedirect('/sign-in');
});

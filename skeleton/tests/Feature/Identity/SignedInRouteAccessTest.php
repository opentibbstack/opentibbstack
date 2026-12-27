<?php

declare(strict_types=1);

use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * What a signed-in session reaches, and what it stops reaching (Phase 2
 * deliverables 5 and 10, decision 0022, task T14).
 *
 * `ots.central` with no argument has meant "an identity, and no current
 * practice" since task T7, and until this task it asked for an identity that
 * nothing created. `GET /account` is the first route to declare it, so this file
 * is where that mode is finally exercised rather than only configured.
 *
 * The other half is the mirror: once somebody is signed in, every
 * `ots.central:pending` route must refuse them. The mode reads "pending" and was
 * deliberately not written as "pending **or** signed in"
 * (`CentralRoute::admits()`), and the refusal is the same redirect a stranger
 * gets — a signed-in person must not be able to re-enter the second-factor
 * screens, where enrolling a further factor is permitted.
 *
 * The host rule on `/account` is not retested here: it is the same `ots.central`
 * middleware the sign-in routes carry, and `CentralHostSignInTest` proves the
 * practice-subdomain and CSRF-ordering halves of it over real requests.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

it('sends a stranger from the landing page to the sign-in screen', function (): void {
    $this->get('http://ots.test/account')->assertRedirect('/sign-in');
});

it('sends a session that is only pending to the sign-in screen', function (): void {
    // A verified password is not an identity. The bare mode asks for one, and
    // this session has not got one yet.
    $this->totpPendingIdentity();

    $this->get('http://ots.test/account')->assertRedirect('/sign-in');
});

it('serves the landing page to a signed-in person', function (): void {
    $this->totpSignedIn();

    $this->get('http://ots.test/account')
        ->assertOk()
        ->assertSee('Signed in')
        // No address and no account type. This account holds no membership, so
        // the picker (task T11) has nothing to list and names no practice; what
        // it names when it does have one is `AccountPickerTest`'s.
        ->assertDontSee('example.invalid');
});

it('refuses every pending route once somebody is signed in', function (string $method, string $path): void {
    $this->totpSignedIn();

    $response = $method === 'GET'
        ? $this->get('http://ots.test'.$path)
        : $this->post('http://ots.test'.$path);

    // The same redirect a stranger gets, from the same middleware: a signed-in
    // person must not learn from the answer that these screens exist for
    // somebody else.
    $response->assertRedirect('/sign-in');
})->with([
    'the code screen' => ['GET', '/sign-in/totp'],
    'the code attempt' => ['POST', '/sign-in/totp'],
    'the enrolment screen' => ['GET', '/sign-in/totp/enrol'],
    'the enrolment attempt' => ['POST', '/sign-in/totp/enrol'],
    'the second-factor page' => ['GET', '/sign-in/second-factor'],
    'the continue step' => ['POST', '/sign-in/continue'],
]);

it('still serves the sign-in screen to a signed-in person', function (): void {
    // Unchanged from task T9, and deliberate: "you are already signed in" is a
    // statement about an account that the person at the keyboard may not be.
    $this->totpSignedIn();

    $this->get('http://ots.test/sign-in')->assertOk()->assertSee('Sign in');
});

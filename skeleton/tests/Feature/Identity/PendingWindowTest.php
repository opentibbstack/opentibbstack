<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * How long "password verified, second factor pending" lasts (Phase 2
 * deliverables 5 and 13, task T12).
 *
 * Task T9 recorded `ots.pending_at` and enforced nothing, and said that whichever
 * task first read the state would decide what a stale one means. Task T12 is that
 * task, and it bounds the window at ten minutes.
 *
 * The reason is not tidiness. The code screen is unthrottled until task T18, so
 * an unbounded pending state would hand somebody who learns a password once an
 * unlimited number of guesses at the second factor, forever. Ten minutes is the
 * bound that costs nothing.
 *
 * It is enforced in `PendingSecondFactor` and not in the middleware or a
 * controller, so there is one place for it and task T13's passkey screens inherit
 * it. Session security is deliverable 13 (task T17), which owns the idle and
 * absolute timeouts and replaces this constant with a configured one.
 *
 * The boundary is asserted at exactly the limit and one second past it, because a
 * window whose edge is whichever comparison was typed is not a decision.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

it('keeps a pending session good at exactly the limit', function (): void {
    $this->totpPendingIdentity();

    $this->travel(PendingSecondFactor::WINDOW_SECONDS)->seconds();

    // Inclusive at the limit, stated as a decision rather than left to the
    // operator that happened to be typed.
    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk()->assertSee('Set up your authenticator');
});

it('stops serving the second factor one second past the limit', function (
    string $method,
    string $path,
): void {
    $this->totpPendingIdentity();

    $this->travel(PendingSecondFactor::WINDOW_SECONDS + 1)->seconds();

    // The same answer as no pending session at all: a stranger must not learn
    // from the answer whether the session they are carrying ever had a password
    // accepted.
    $this->call($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
})->with([
    'GET /sign-in/totp/enrol' => ['GET', '/sign-in/totp/enrol'],
    'POST /sign-in/totp/enrol' => ['POST', '/sign-in/totp/enrol'],
    'GET /sign-in/totp' => ['GET', '/sign-in/totp'],
    'POST /sign-in/totp' => ['POST', '/sign-in/totp'],
]);

it('refuses a correct code from a stale pending session', function (): void {
    [, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    $this->totpSignIn();

    $this->travel(PendingSecondFactor::WINDOW_SECONDS + 1)->seconds();

    // Correct for this moment, and refused anyway: the session is what expired.
    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret)])
        ->assertRedirect('/sign-in');

    expect(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('starts the window at the password and not at the last request', function (): void {
    $this->totpPendingIdentity();

    // Nine minutes of activity does not extend it: an activity-based window would
    // let somebody hold the unthrottled code screen open by guessing.
    $this->travel(540)->seconds();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $this->travel(61)->seconds();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertRedirect('/sign-in');
});

it('still audits a sign-out from a stale pending session', function (): void {
    $identity = $this->totpPendingIdentity();

    $baseline = $this->landlordAuditBaseline;

    $this->travel(PendingSecondFactor::WINDOW_SECONDS + 1)->seconds();

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // `identityId()` deliberately does not apply the window: a stale session is
    // still a session worth auditing the end of, and the entry says which account
    // it was.
    $entries = AuditEntry::query()
        ->where('id', '>', $baseline)
        ->where('action', VerifyCredentials::AUDIT_ACTION_SIGNED_OUT)
        ->get();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id)
        ->and($entries[0]->tenant_id)->toBeNull();
});

it('is ten minutes, and says so in one place', function (): void {
    expect(PendingSecondFactor::WINDOW_SECONDS)->toBe(600);
});

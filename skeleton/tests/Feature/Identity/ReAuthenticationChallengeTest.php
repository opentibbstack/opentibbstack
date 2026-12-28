<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\RecentFactor;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * A sign-in challenge cannot satisfy a confirmation, and the reverse (MASTERPLAN
 * Phase 2 deliverable 13, decision 0026 section 13, decision 0021 section 5, task
 * T17 PR B).
 *
 * The mechanism is the key split rather than a purpose string: the sign-in
 * ceremony stores `ots.passkey_challenge*`, which `PendingSecondFactor::completed()`
 * clears, and the confirmation stores `ots.recent_challenge*`, which the sign-in
 * screens cannot reach because they declare `ots.central:pending` and a signed-in
 * session does not satisfy it. Two challenges that are not in the same place
 * cannot be confused.
 *
 * A challenge is also bound to one account and consumed before verification.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, PasskeyFixtures::class);

it('leaves no sign-in challenge in a signed-in session', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    // Cleared by the completed sign-in, so there is nothing for a confirmation to
    // pick up even if one tried.
    expect(session()->get(PendingSecondFactor::PASSKEY_CHALLENGE_KEY))->toBeNull()
        ->and(session()->get(RecentFactor::CHALLENGE_KEY))->toBeNull();
});

it('issues a confirmation challenge under its own key and leaves the sign-in key alone', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    expect($this->recentChallenge())->not->toBe('')
        ->and(session()->get(PendingSecondFactor::PASSKEY_CHALLENGE_KEY))->toBeNull()
        ->and(session()->get(RecentFactor::CHALLENGE_IDENTITY_KEY))->toBeInt();
});

it('refuses a confirmation posted with no challenge issued', function (): void {
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    // The challenge the *sign-in* page issued, captured before the sign-in
    // completes and therefore before it is cleared.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $signInChallenge = $this->passkeyChallenge();

    expect($signInChallenge)->not->toBe('');

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    // Posted to the confirmation route without ever loading its page: there is no
    // `ots.recent_challenge`, so the assertion is refused before the signature is
    // looked at.
    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => $authenticator->assert(
            $signInChallenge,
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 3,
            userHandle: (string) $identityId,
        ),
    ])->assertStatus(422);
});

it('refuses a confirmation challenge posted to the sign-in route', function (): void {
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $challenge = $this->recentChallenge();

    // `ots.central:pending` answers first: a signed-in session is not a pending
    // one, so the assertion is never read. A request expecting JSON gets the
    // neutral not-found page rather than the redirect a browser gets, because a
    // redirect to an HTML form is not an answer an API client can use
    // (`Access\CentralRoute`'s rule since task T9).
    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $challenge,
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 3,
            userHandle: (string) $identityId,
        ),
    ])->assertNotFound();

    // And the confirmation's own challenge is untouched by the attempt, so the
    // real page still works.
    expect($this->recentChallenge())->toBe($challenge);
});

it('replaces a confirmation challenge on every page load', function (): void {
    // One challenge per session: a second tab invalidates the first. A per-tab
    // store would mean a tab identifier from the client deciding which challenge
    // is valid, which is the kind of claim AGENTS.md rule 17 refuses.
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $first = $this->recentChallenge();

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $second = $this->recentChallenge();

    expect($second)->not->toBe($first);

    // The older tab's ceremony is refused; the newer tab's works.
    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => $authenticator->assert(
            $first,
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 4,
            userHandle: (string) $identityId,
        ),
    ])->assertStatus(422);
});

it('forgets a confirmation challenge whatever the ceremony came to', function (): void {
    // Consumed before verification, so a failed ceremony leaves nothing to grind
    // signatures against, and the next click has to reload the page.
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    expect($this->recentChallenge())->not->toBe('');

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => '{"id":"nope"}'])
        ->assertStatus(422);

    expect($this->recentChallenge())->toBe('')
        ->and(session()->get(RecentFactor::CHALLENGE_AT_KEY))->toBeNull()
        ->and(session()->get(RecentFactor::CHALLENGE_IDENTITY_KEY))->toBeNull();
});

it('refuses a challenge issued to another account', function (): void {
    // The second lock on the same door decision 0021 section 6 put on a pass,
    // applied to a challenge. Task T16 inherits a refusal from it.
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $challenge = $this->recentChallenge();

    // Everything else left exactly as the page left it, and only the owner
    // rewritten.
    $this->withSession([RecentFactor::CHALLENGE_IDENTITY_KEY => $identityId + 1]);

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => $authenticator->assert(
            $challenge,
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 5,
            userHandle: (string) $identityId,
        ),
    ])->assertStatus(422);
});

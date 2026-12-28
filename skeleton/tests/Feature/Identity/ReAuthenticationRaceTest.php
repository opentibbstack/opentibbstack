<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\ReAuthenticateController;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\ReAuthentication;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\SessionEnded;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * What happens when something moves halfway through (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 13, task T17 PR B).
 *
 * Four states, and each fails closed: a credential version that changes before
 * the request, a version that changes between the session gate's unlocked
 * comparison and the lock inside the transaction, a session that ends while the
 * page is open, and two attempts that meet the same single-use credential.
 *
 * The second is the one the lock exists for. The gate compares the stamp against
 * the identity row the guard loaded; the transaction compares it again under
 * `FOR UPDATE`, so a reset committing between the two is refused with nothing
 * written rather than waved through.
 */

uses(
    RollsBackLandlordRows::class,
    TotpFixtures::class,
    RecoveryFixtures::class,
    PasskeyFixtures::class,
    StampsSessions::class,
);

it('refuses a correct code once the credentials have changed', function (): void {
    [$identity, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    // What `ots:reset-identity-factors` does to the column, with the session
    // standing. The gate notices on this very request, so the person meets the
    // session-ended page and never the confirmation.
    $this->staleByReset((int) $identity->id);
    $this->forgetResolvedGuards();

    $floor = (int) AuditEntry::query()->max('id');

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])
        ->assertStatus(303)
        ->assertRedirect(route(SessionEnded::ROUTE, [], absolute: false));

    // One entry for the session the platform ended, and none for a confirmation.
    $actions = array_map(
        static fn (AuditEntry $entry): string => (string) $entry->action,
        AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get()->all(),
    );

    expect($actions)->not->toContain(ReAuthentication::AUDIT_ACTION);
});

it('refuses under the lock when the version moves after the gate has looked', function (): void {
    // The window the lock closes. The gate reads the identity row through the
    // guard's user provider at the top of the request; the version is raised
    // after that and before the transaction, so only the locked comparison can
    // catch it.
    [$identity, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    // Raised without forgetting the resolved guard, so the gate's own comparison
    // is made against the row as it was: exactly the state a reset committing
    // mid-request produces.
    $this->staleByPasswordChange((int) $identity->id);

    $before = session()->get(RecentFactor::AT_KEY);
    $floor = (int) AuditEntry::query()->max('id');

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])
        ->assertStatus(422)
        ->assertSee(ReAuthenticateController::REFUSAL);

    // Nothing written, nothing audited, no pass — and the step was not spent, so
    // the account's own factor is unharmed.
    expect(AuditEntry::query()->where('id', '>', $floor)->count())->toBe(0)
        ->and(session()->get(RecentFactor::AT_KEY))->toBe($before)
        ->and($this->totpFactor((int) $identity->id)?->last_step)->not->toBe($this->totpStep());
});

it('accepts exactly one of two attempts carrying the same code', function (): void {
    // The conditional UPDATE is the arbiter, as it is at sign-in: the database
    // decides, so two POSTs cannot both pass and no lock beyond the identity row
    // is needed.
    [, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $code = $this->totpCode($secret);

    $this->post(self::HOST.'/re-authenticate', ['code' => $code])->assertStatus(303);
    $this->post(self::HOST.'/re-authenticate', ['code' => $code])->assertStatus(422);
});

it('accepts exactly one of two assertions carrying the same counter', function (): void {
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $response = $authenticator->assert(
        $this->recentChallenge(),
        self::PASSKEY_HOST,
        self::PASSKEY_ORIGIN,
        signCount: 20,
        userHandle: (string) $identityId,
    );

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => $response])->assertOk();

    // The second carries a challenge that has already been consumed, so it is
    // refused before the counter is even looked at — which is the point of
    // consuming it first and unconditionally.
    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => $response])
        ->assertStatus(422);

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(20);
});

it('never reaches the audited regression from a stale session', function (): void {
    // `VerifyPasskey::advance()`'s rule, kept on this surface: a stale session is
    // not a counter regression, and reaching that entry means a valid signature
    // over a live challenge against a counter that went backwards — which the
    // Phase 4 dashboard reads as possible cloning.
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $response = $authenticator->assert(
        $this->recentChallenge(),
        self::PASSKEY_HOST,
        self::PASSKEY_ORIGIN,
        signCount: 30,
        userHandle: (string) $identityId,
    );

    // The version moves after the page was served and after the gate would have
    // looked, so the refusal happens under the lock.
    $this->staleByPasswordChange($identityId);

    $floor = (int) AuditEntry::query()->max('id');

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => $response])
        ->assertStatus(422);

    $actions = array_map(
        static fn (AuditEntry $entry): string => (string) $entry->action,
        AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get()->all(),
    );

    expect($actions)->not->toContain(VerifyPasskey::AUDIT_ACTION_COUNTER_REGRESSED)
        ->and($actions)->not->toContain(ReAuthentication::AUDIT_ACTION)
        // And the counter did not move either.
        ->and($this->passkeys($identityId)[0]->sign_count)->toBe(0);
});

it('answers a confirmation whose session ended halfway with the session-ended page', function (): void {
    // The gate runs ahead of everything here, so nothing is verified, nothing is
    // written and no pass is recorded.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [, $secret] = $this->totpSignedIn();

    $this->travel(6)->minutes();

    $floor = (int) AuditEntry::query()->max('id');

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])
        ->assertStatus(303)
        ->assertRedirect(route(SessionEnded::ROUTE, [], absolute: false));

    $actions = array_map(
        static fn (AuditEntry $entry): string => (string) $entry->action,
        AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get()->all(),
    );

    expect($actions)->not->toContain(ReAuthentication::AUDIT_ACTION);
});

it('answers a JSON confirmation whose session ended halfway with 401', function (): void {
    // Correction 6's state, and the one the browser half cannot tell from a
    // refusal: 401 with a message and **no** `ok` field, which `public/js/passkey.js`
    // renders as its refusal sentence. Written down in the report rather than
    // worked around in the script.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $this->travel(6)->minutes();

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => '{}'])
        ->assertStatus(401)
        ->assertExactJson(['message' => SessionEnded::MESSAGE]);
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\SignInUnavailable;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Identity\VerifyTotp;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\CleansLandlordRows;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\TotpFixtures;

/*
 * Enrolling a factor under a lock (Phase 2 deliverable 5, decision 0023 sections
 * 7 and 8, task T14).
 *
 * Two things this file is about, and they are the same thing from two sides.
 *
 * **Showing the authenticator secret is a write.** `beginEnrolment()` creates the
 * factor row on its first call, so it runs inside one transaction that locks the
 * identity row, compares the credential version under that lock and asks the
 * enrolment rule, before it reads or creates anything. Without the lock a pending
 * session that is stale by an operator reset could win the race and plant a
 * secret it knows — which the real person would then be shown on that very screen
 * and would add to their authenticator app.
 *
 * **An unconfirmed enrolment is no longer "always" finishable.** Decision 0021
 * section 6 said it was, and task T13 read that literally: an unconfirmed row was
 * let through without asking `SecondFactorEnrolment` at all. So an account that
 * gained a passkey after abandoning a setup could still have that setup finished
 * by somebody holding only the password. From task T14 the rule is asked at every
 * enrolment step, and storing a passkey discards an unconfirmed row in the same
 * transaction. An abandoned setup can still be finished — `SecondFactorEnrolment`
 * still permits it while the account holds no confirmed factor — and
 * `SecondFactorEnrolmentTest`'s case for that is unchanged.
 *
 * On CleansLandlordRows, for the reason `RecoveryCodeConcurrencyTest` gives: a
 * second connection cannot see rows held in another connection's transaction.
 *
 * Audit assertions count after $this->landlordAuditBaseline.
 */

uses(CleansLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class, RecoveryFixtures::class);

afterEach(function (): void {
    $this->forgetProbeConnection();
});

it('locks the identity row before it reads or writes the factor row', function (): void {
    $this->totpIdentity();
    $this->totpSignIn();

    $statements = [];

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        function (object $query) use (&$statements): void {
            if (is_string($query->sql)) {
                $statements[] = strtolower($query->sql);
            }
        },
    );

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $lock = null;
    $firstFactorStatement = null;

    foreach ($statements as $index => $sql) {
        if ($lock === null && str_contains($sql, Identity::TABLE) && str_contains($sql, 'for update')) {
            $lock = $index;
        }

        if ($firstFactorStatement === null && str_contains($sql, TotpFactor::TABLE)) {
            $firstFactorStatement = $index;
        }
    }

    expect($lock)->not->toBeNull()
        ->and($firstFactorStatement)->not->toBeNull()
        ->and($lock)->toBeLessThan($firstFactorStatement);
});

it('waits for the identity row, and answers unavailable rather than carrying on', function (): void {
    $identity = $this->totpIdentity();
    $this->totpSignIn();

    $probe = $this->probeConnection();

    // One second on the application's own session, so a blocked enrol page fails
    // quickly instead of hanging the suite for MySQL's 50-second default. A
    // constant statement with nothing interpolated into it.
    DB::connection(LandlordMigrations::CONNECTION)->statement('SET SESSION innodb_lock_wait_timeout = 1');

    $probe->beginTransaction();

    try {
        // The probe holds the identity row, standing in for the other request.
        $probe->table(Identity::TABLE)->where('id', $identity->id)->lockForUpdate()->value('id');

        // The enrol page cannot take the lock, so it cannot read or create the
        // factor row: it answers "temporarily unavailable" and writes nothing,
        // which is the right direction to fail in.
        $this->get('http://ots.test/sign-in/totp/enrol')
            ->assertStatus(503)
            ->assertSee(SignInUnavailable::MESSAGE);
    } finally {
        $probe->rollBack();

        DB::connection(LandlordMigrations::CONNECTION)->statement('SET SESSION innodb_lock_wait_timeout = 50');
    }

    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull();
});

it('plants no secret for a session that is stale by a reset', function (): void {
    // The attack the lock and the version check close together. The session
    // below holds a verified password from before the reset; after it, the enrol
    // screen must create nothing, so that the real person's next enrolment gets a
    // secret this session never saw.
    $identity = $this->totpIdentity();
    $this->totpSignIn();

    $this->staleByReset((int) $identity->id);

    $this->get('http://ots.test/sign-in/totp/enrol')->assertRedirect('/sign-in');

    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull();

    // And the real person, signing in afterwards with a new password, gets a
    // fresh row.
    app(SetIdentityPassword::class)->set((int) $identity->id, self::SECOND_PASSWORD);

    $this->post('http://ots.test/sign-out');

    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::SECOND_PASSWORD,
    ])->assertRedirect('/sign-in/totp/enrol');

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->not->toBeNull();
});

it('discards an unconfirmed authenticator setup when a passkey is stored', function (): void {
    $this->enablePasskeys();

    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    // An authenticator setup, shown and abandoned.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    expect($secret)->not->toBe('');

    $baseline = (int) AuditEntry::query()->max('id');

    // A passkey, enrolled from the same session, which may because the account
    // holds no confirmed factor.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'A key',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    // The abandoned row is gone, in the same transaction as the credential.
    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull()
        ->and($this->passkeys((int) $identity->id))->toHaveCount(1);

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    $discarded = array_values(array_filter(
        $entries,
        static fn (AuditEntry $entry): bool => $entry->action === VerifyTotp::AUDIT_ACTION_ENROLMENT_DISCARDED,
    ));

    expect($discarded)->toHaveCount(1)
        ->and($discarded[0]->subject_id)->toBe((string) $identity->id)
        // Written from a pending session, so the account is not the actor
        // (decision 0022 section 3).
        ->and($discarded[0]->actor_id)->toBeNull();

    // And the bypass this closes: from a **password-only** session the abandoned
    // secret cannot be confirmed any more. This session may still enrol an
    // authenticator — it passed a factor — which is the distinction decision 0021
    // section 6 is about, so the test starts a fresh one.
    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])
        ->assertRedirect('/sign-in/passkey');

    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull();
});

it('leaves a confirmed authenticator alone when a passkey is stored', function (): void {
    $this->enablePasskeys();

    [$identity] = $this->totpEnrolled();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Both factors',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    // A working second factor, which only the operator reset removes.
    expect(TotpFactor::query()->where('identity_id', $identity->id)->first()?->isConfirmed())->toBeTrue()
        ->and(PasskeyFactor::query()->where('identity_id', $identity->id)->count())->toBe(1);
});

it('asks the enrolment rule inside the locked transaction', function (): void {
    // The re-check that stops two sessions both storing a "first" factor of
    // different kinds. What a single-process test can assert is that the question
    // is asked where it has to be asked — after the lock and before the write —
    // rather than only before the transaction opened.
    $this->enablePasskeys();

    [$identityId] = $this->passkeyEnrolled();

    // A fresh, password-only session: the session that enrolled the passkey has
    // passed a factor and may legitimately add an authenticator.
    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    $statements = [];

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        function (object $query) use (&$statements): void {
            if (is_string($query->sql)) {
                $statements[] = strtolower($query->sql);
            }
        },
    );

    // An account protected by a passkey asking for the authenticator screen: the
    // rule refuses, and the refusal is decided with the row locked.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertRedirect('/sign-in/passkey');

    $locked = array_values(array_filter(
        $statements,
        static fn (string $sql): bool => str_contains($sql, Identity::TABLE) && str_contains($sql, 'for update'),
    ));

    expect($locked)->not->toBe([])
        ->and(TotpFactor::query()->where('identity_id', $identityId)->first())->toBeNull();
});

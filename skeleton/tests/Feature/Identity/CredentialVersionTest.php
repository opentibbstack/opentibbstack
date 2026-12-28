<?php

declare(strict_types=1);

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Identity\DummyCredential;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * A pending session does not outlive the credentials it was opened on (Phase 2
 * deliverable 5, decision 0023 section 7, task T14).
 *
 * Taking a password away is not enough. A pending second-factor session is good
 * for ten minutes, and during those ten minutes somebody who learned the old
 * password can still enrol a factor, create recovery codes or finish signing in —
 * so an operator who has just reset an account has not yet taken it back.
 * `identities.credential_version` is what makes the change retroactive across
 * that window.
 *
 * ## The two columns of the matrix, and why one of them is the honest one
 *
 * **A password change** raises the version and leaves the factor rows and the
 * codes where they are, so a refusal afterwards has exactly one cause. That is
 * the column that isolates this check.
 *
 * **An operator reset** raises the version *and* deletes the authenticator, the
 * passkeys and the codes, so a refusal afterwards is over-determined. It is kept
 * because it is the real operator path and the one a reader will ask about, and
 * it is labelled rather than dressed up as a proof of the version check.
 *
 * Audit assertions count after $this->landlordAuditBaseline.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class, RecoveryFixtures::class);

/**
 * Make the current pending session stale, either way round.
 */
function versionStale(string $how, int $identityId): void
{
    $how === 'reset'
        ? test()->staleByReset($identityId)
        : test()->staleByPasswordChange($identityId);
}

/**
 * Both columns of the matrix, as a dataset.
 *
 * @return array<string, array{0: string}>
 */
dataset('staleness', [
    'after a password change' => ['password'],
    'after an operator reset' => ['reset'],
]);

it('refuses the authenticator enrolment screen, and creates no row', function (string $how): void {
    $identity = $this->totpIdentity();
    $this->totpSignIn();

    versionStale($how, (int) $identity->id);

    $this->get('http://ots.test/sign-in/totp/enrol')->assertRedirect('/sign-in');

    // Nothing planted: the screen writes the factor row on its first call, which
    // is why it compares the version under a lock rather than as a plain read.
    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull();
})->with('staleness');

it('refuses the authenticator enrolment POST, and confirms nothing', function (string $how): void {
    $identity = $this->totpIdentity();
    $this->totpSignIn();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    versionStale($how, (int) $identity->id);

    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])
        ->assertRedirect('/sign-in');

    // Either the row is gone (a password change discards an unconfirmed
    // enrolment, decision 0023 section 8) or it is still unconfirmed. Neither is
    // a usable factor.
    expect(TotpFactor::query()->where('identity_id', $identity->id)->first()?->isConfirmed())
        ->not->toBeTrue();
})->with('staleness');

it('refuses a code at the sign-in screen, and does not move the step', function (string $how): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();
    $this->travel(60)->seconds();

    $before = $this->totpFactor((int) $identity->id)?->last_step;

    versionStale($how, (int) $identity->id);

    // Rendered in place with 422, the way every refused code is: the refusal
    // sentence is the same one a wrong code gets, which is the point.
    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret)])
        ->assertStatus(422);

    $after = $this->totpFactor((int) $identity->id)?->last_step;

    expect($after)->toBe($how === 'reset' ? null : $before)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBeNull();
})->with('staleness');

it('refuses the passkey enrolment screen', function (string $how): void {
    $this->enablePasskeys();

    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    versionStale($how, (int) $identity->id);

    // No options, so the screen sends the person wherever core says they can go —
    // which for an account holding no factor is the authenticator enrolment
    // screen, and that one refuses the stale session in turn.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertRedirect('/sign-in/totp/enrol');

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertRedirect('/sign-in');

    expect($this->passkeys((int) $identity->id))->toBe([])
        ->and(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull();
})->with('staleness');

it('refuses the passkey enrolment POST, and stores no credential', function (string $how): void {
    $this->enablePasskeys();

    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $challenge = $this->passkeyChallenge();

    versionStale($how, (int) $identity->id);

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'A key',
        'response' => PasskeyAuthenticator::create()->register(
            $challenge,
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertStatus(422);

    expect($this->passkeys((int) $identity->id))->toBe([]);
})->with('staleness');

it('refuses a valid assertion without calling it a counter regression', function (): void {
    // R4, and the one case in this file that uses the password column only: a
    // reset deletes the credential, and what is being proved here is that a
    // **valid** signature over a live challenge, from a stale session, is refused
    // silently. `identity.passkey_counter_regressed` is the only audited refusal
    // in Phase 2 and the Phase 4 security dashboard reads it as possible
    // credential cloning, so a stale session must never produce one.
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $challenge = $this->passkeyChallenge();

    $before = PasskeyFactor::query()->where('identity_id', $identityId)->first()?->sign_count;

    $this->staleByPasswordChange($identityId);

    $baseline = (int) AuditEntry::query()->max('id');

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $challenge,
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 50,
            userHandle: (string) $identityId,
        ),
    ])->assertStatus(422);

    $entries = AuditEntry::query()->where('id', '>', $baseline)->get()->all();

    expect(array_filter(
        $entries,
        static fn (AuditEntry $entry): bool => $entry->action === VerifyPasskey::AUDIT_ACTION_COUNTER_REGRESSED,
    ))->toBe([])
        // Nothing audited at all, and the counter did not move.
        ->and($entries)->toBe([])
        ->and(PasskeyFactor::query()->where('identity_id', $identityId)->first()?->sign_count)->toBe($before)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBeNull();
});

it('still audits a real counter regression, from a session that is not stale', function (): void {
    // The control for the test above: the two cases are asserted side by side,
    // because the point is that they are told apart.
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    // One accepted assertion at a non-zero counter, so the stored counter is
    // above zero and a replay at the same value is a regression.
    $this->passkeyAssert($identityId, $authenticator, 20)->assertOk();

    $baseline = (int) AuditEntry::query()->max('id');

    $this->passkeyAssert($identityId, $authenticator, 20)->assertStatus(422);

    $actions = array_map(
        static fn (AuditEntry $entry): string => $entry->action,
        AuditEntry::query()->where('id', '>', $baseline)->get()->all(),
    );

    expect($actions)->toContain(VerifyPasskey::AUDIT_ACTION_COUNTER_REGRESSED);
});

it('refuses the code-creation POST, and writes no rows', function (string $how): void {
    [$identity] = $this->totpEnrolled();

    versionStale($how, (int) $identity->id);

    $this->post('http://ots.test/sign-in/recovery-codes')->assertRedirect('/sign-in/second-factor');

    expect($this->recoveryCodeRows((int) $identity->id))->toBe([]);
})->with('staleness');

it('refuses a recovery code, and does not spend it', function (string $how): void {
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    versionStale($how, (int) $identity->id);

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertStatus(422);

    // Either the rows are gone (a reset deletes them) or none is spent.
    foreach ($this->recoveryCodeRows((int) $identity->id) as $row) {
        expect($row->used_at)->toBeNull();
    }

    expect(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBeNull();
})->with('staleness');

it('refuses the Continue POST, and calls no guard', function (string $how): void {
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    versionStale($how, (int) $identity->id);

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        // Ended, because this is not the missing-codes refusal.
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse()
        ->and((int) $identity->id)->toBeGreaterThan(0);
})->with('staleness');

it('refuses a session that holds no version at all', function (string $path, string $method): void {
    // The state every pending session is in on the day the migration runs: it
    // cannot say which version it saw, and a session that cannot say is refused.
    // Fail closed, one answer for every cause.
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    session()->forget(PendingSecondFactor::CREDENTIAL_VERSION_KEY);
    session()->save();

    expect(app(PendingSecondFactor::class)->credentialVersion())->toBeNull();

    $response = $method === 'get'
        ? $this->get('http://ots.test'.$path)
        : $this->post('http://ots.test'.$path, ['code' => '000000']);

    // Every one of them answers as it answers a stranger.
    $response->assertRedirect();

    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and((int) $identity->id)->toBeGreaterThan(0);
})->with([
    'the enrolment screen' => ['/sign-in/totp/enrol', 'get'],
    'the Continue POST' => ['/sign-in/continue', 'post'],
    'the code-creation POST' => ['/sign-in/recovery-codes', 'post'],
]);

it('lets a session begun after the change work normally', function (): void {
    // The control: the check refuses staleness and not everything.
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    $this->staleByPasswordChange((int) $identity->id);

    $this->post('http://ots.test/sign-out');

    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::SECOND_PASSWORD,
    ])->assertRedirect('/sign-in/totp');

    expect(app(PendingSecondFactor::class)->credentialVersion())
        ->toBe($this->credentialVersion((int) $identity->id));

    $this->travel(60)->seconds();

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($this->totpSecret((int) $identity->id))])
        ->assertOk();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    expect($this->app->make('auth')->guard()->check())->toBeTrue();
});

it('raises the version by one, in SQL, for each command', function (): void {
    $identity = $this->totpIdentity();

    $first = $this->credentialVersion((int) $identity->id);

    // Two already: the column defaults to 1 and the first password an operator
    // sets raises it, which is right — anything pending from before that password
    // existed should not survive it either.
    expect($first)->toBe(2);

    // Three raises in a row. The raise is `credential_version =
    // credential_version + 1` on the row rather than a read-modify-write from the
    // attribute on a loaded model — the model `SetIdentityPassword` writes the
    // password through never had the column loaded at all, so a read-modify-write
    // would have written 1 every time and the count would stand still here.
    $this->staleByPasswordChange((int) $identity->id);

    expect($this->credentialVersion((int) $identity->id))->toBe($first + 1);

    $this->staleByPasswordChange((int) $identity->id);

    expect($this->credentialVersion((int) $identity->id))->toBe($first + 2);

    $this->staleByReset((int) $identity->id);

    expect($this->credentialVersion((int) $identity->id))->toBe($first + 3);
});

it('stores the version the row held before the password was compared', function (): void {
    // The rule `PendingSecondFactor::begin()` states: the version comes off the
    // row that was read, never from a fresh read afterwards. A hasher that raises
    // the version from inside `check()` puts the change exactly in the window
    // between the two, which is the window an operator's command really lands in.
    $identity = $this->totpIdentity('racer');

    $before = $this->credentialVersion((int) $identity->id);

    $real = $this->app->make(HashManager::class);

    $raising = new class($real, (int) $identity->id) implements Hasher
    {
        public function __construct(private readonly Hasher $inner, private readonly int $identityId) {}

        public function info($hashedValue)
        {
            return $this->inner->info($hashedValue);
        }

        public function make(#[SensitiveParameter] $value, array $options = [])
        {
            return $this->inner->make($value, $options);
        }

        public function check(#[SensitiveParameter] $value, $hashedValue, array $options = [])
        {
            DB::connection(LandlordMigrations::CONNECTION)
                ->table(Identity::TABLE)
                ->where('id', $this->identityId)
                ->increment('credential_version');

            return $this->inner->check($value, $hashedValue, $options);
        }

        public function needsRehash($hashedValue, array $options = [])
        {
            return $this->inner->needsRehash($hashedValue, $options);
        }
    };

    $this->app->instance('hash', $raising);
    $this->app->forgetInstance(DummyCredential::class);
    $this->app->forgetInstance(VerifyCredentials::class);
    $this->app->forgetInstance(VerifiesCredentials::class);

    $this->totpSignIn('racer');

    // The session recorded the pre-comparison value, which the row no longer
    // holds, so this session is stale from the moment it was opened — fail
    // closed, which is the whole point.
    expect(app(PendingSecondFactor::class)->credentialVersion())->toBe($before)
        ->and($this->credentialVersion((int) $identity->id))->toBe($before + 1);

    $this->get('http://ots.test/sign-in/totp/enrol')->assertRedirect('/sign-in');

    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull();
});

it('compares under a lock when the step writes, and without one when it renders', function (): void {
    $this->enablePasskeys();

    [$identity] = $this->totpEnrolled();

    $locked = function (callable $act): bool {
        $seen = false;

        DB::connection(LandlordMigrations::CONNECTION)->listen(
            function (object $query) use (&$seen): void {
                if (is_string($query->sql)
                    && str_contains(strtolower($query->sql), Identity::TABLE)
                    && str_contains(strtolower($query->sql), 'for update')) {
                    $seen = true;
                }
            },
        );

        $act();

        return $seen;
    };

    // A writing step: the Continue POST, which audits a sign-in.
    expect($locked(fn () => $this->post('http://ots.test/sign-in/recovery-codes')->assertOk()))->toBeTrue();

    // A rendering step: the passkey enrolment screen, which stores a challenge in
    // the session and nothing about the account.
    expect($locked(fn () => $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk()))
        ->toBeFalse()
        ->and((int) $identity->id)->toBeGreaterThan(0);
});

it('ends a session that is already signed in', function (): void {
    // The gap this test recorded until task T17, now closed and asserted the
    // other way round. Phase 2 had no session index, no sign-out everywhere and
    // no AuthenticateSession in the stack, so a credential change took the
    // account back from the **next** sign-in and did nothing about a session
    // already holding one.
    //
    // What closed it is this very column: a signed-in session carries the number
    // it was opened against (`Identity\SessionLifetime`), and
    // `Identity\EnforceSessionLifetime` compares it against the identity row the
    // guard loads anyway — so raising it reaches every session of the account on
    // every host, on the next request each makes. The command is unchanged; what
    // changed is that something now reads the number on the way in.
    [$identity] = $this->totpSignedIn();

    expect($this->app->make('auth')->guard()->check())->toBeTrue();

    $this->staleByPasswordChange((int) $identity->id);

    // The guard is a singleton in the container and `Auth::login()` memoised the
    // model it was handed, so without this every later request in this test would
    // see the row as it stood at the sign-in. A real request has a fresh guard and
    // resolves the account through the user provider, which is a SELECT — the same
    // call `SignOutTest` makes for the same reason.
    $this->app->make('auth')->forgetGuards();

    $this->get('http://ots.test/account')->assertRedirect('/session-ended');

    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and(RecoveryCode::SET_SIZE)->toBe(10);
});

it('ends a session that is already signed in when the factors are reset', function (): void {
    // The other operator command, and the one MASTERPLAN names: a reset nulls the
    // password, deletes every factor and every recovery code and raises this
    // column, and until task T17 it did nothing about a session already signed in.
    [$identity] = $this->totpSignedIn();

    $this->staleByReset((int) $identity->id);

    $this->app->make('auth')->forgetGuards();

    $this->get('http://ots.test/account')->assertRedirect('/session-ended');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

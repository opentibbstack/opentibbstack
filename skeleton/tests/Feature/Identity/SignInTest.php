<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\SignInUnavailable;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;

/*
 * Central sign-in, over real requests (Phase 2 deliverable 3, decisions 0004,
 * 0016 and 0017, task T9).
 *
 * What this file proves: the screen is reachable with no identity on a central
 * host, a correct password reaches "second factor pending" and nothing further,
 * nobody is signed in, the session id changes, sign-out clears it, and a sign-in
 * that cannot be audited does not happen.
 *
 * Task T12 changed one thing here and nothing else: an accepted password now
 * redirects to the second factor instead of rendering a page that said the second
 * factor did not exist. Every other assertion is as task T9 wrote it, including
 * every assertion that nobody is signed in.
 *
 * The enumeration promise — five causes, one answer, one hash — is in
 * SignInEnumerationTest. The input edge cases are in SignInInputTest. The
 * account-type rule is in SignInAccountTypeTest. The host rule and the CSRF
 * ordering are in CentralHostSignInTest.
 *
 * Passwords here are committed fixtures and are credentials for nothing: they
 * protect accounts that exist for one test inside one rolled-back transaction.
 * Addresses are under a reserved example domain.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs. Audit assertions read
 * $this->landlordAuditBaseline and never an absolute count.
 */

uses(RollsBackLandlordRows::class, StampsSessions::class);

const T9_PASSWORD = 'correct horse battery';

/**
 * One identity that can sign in, with a password set the way an operator sets
 * one.
 */
function t9SignInIdentity(
    string $local = 'signin',
    AccountType $type = AccountType::PracticeUser,
): Identity {
    $identity = app(CreateIdentity::class)->create($local.'@example.invalid', $type);

    app(SetIdentityPassword::class)->set((int) $identity->id, T9_PASSWORD);

    return $identity;
}

/**
 * The audit entries written after a point, in order.
 *
 * @return list<AuditEntry>
 */
function t9SignInEntries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

it('serves the sign-in screen to nobody at all', function (): void {
    $this->get('http://ots.test/sign-in')
        ->assertOk()
        ->assertSee('Sign in')
        // No reason to be here is given away, and nothing says what the platform
        // is or which practices it holds.
        ->assertDontSee('practice', escape: false);
});

it('accepts a correct password and stops at the second factor', function (): void {
    $identity = t9SignInIdentity();

    $response = $this->post('http://ots.test/sign-in', [
        'email' => 'signin@example.invalid',
        'password' => T9_PASSWORD,
    ]);

    // Task T12 built the second factor, so this redirects to it instead of
    // rendering "One more step". The destination is the enrolment screen because
    // this identity has no factor yet.
    $response->assertRedirect('/sign-in/totp/enrol');

    // Nobody is signed in. MFA is mandatory from the first sign-in and arrives
    // with tasks T12 to T14, so neither task calls the guard.
    expect($this->app->make('auth')->guard()->check())->toBeFalse();

    $response->assertSessionHas(PendingSecondFactor::IDENTITY_KEY, (int) $identity->id)
        ->assertSessionHas(PendingSecondFactor::SINCE_KEY);
});

it('regenerates the session id when a password is accepted', function (): void {
    t9SignInIdentity();

    $this->get('http://ots.test/sign-in')->assertOk();

    $before = session()->getId();

    $this->post('http://ots.test/sign-in', [
        'email' => 'signin@example.invalid',
        'password' => T9_PASSWORD,
    ])->assertRedirect('/sign-in/totp/enrol');

    // Fixation: a session id somebody else chose must not become the session
    // that holds a verified password.
    expect(session()->getId())->not->toBe($before)
        ->and(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBeInt();
});

it('audits an accepted password by id, with no address anywhere in the entry', function (): void {
    $identity = t9SignInIdentity();

    // After the fixture, which writes identity.created and identity.password_set
    // of its own. $this->landlordAuditBaseline is the floor for the whole test;
    // this is the floor for the request.
    $baseline = (int) DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->max('id');

    $this->post('http://ots.test/sign-in', [
        'email' => 'signin@example.invalid',
        'password' => T9_PASSWORD,
    ])->assertRedirect('/sign-in/totp/enrol');

    $entries = t9SignInEntries($baseline);

    expect($entries)->toHaveCount(1)
        // The whole test wrote three: the two from the fixture and this one.
        ->and(t9SignInEntries($this->landlordAuditBaseline))->toHaveCount(3);

    $entry = $entries[0];

    expect($entry->action)->toBe(VerifyCredentials::AUDIT_ACTION_VERIFIED)
        ->and($entry->subject_type)->toBe(VerifyCredentials::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->id)
        ->and($entry->tenant_id)->toBeNull()
        ->and($entry->context)->toBe(['second_factor' => VerifyCredentials::SECOND_FACTOR_PENDING]);

    $raw = DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->where('id', $entry->id)
        ->first();

    expect(json_encode($raw))->not->toContain('example.invalid')
        ->and(json_encode($raw))->not->toContain(T9_PASSWORD);
});

it('does not sign anybody in when the sign-in cannot be audited', function (): void {
    t9SignInIdentity();

    // The audit log is the one thing allowed to fail an accepted password:
    // AGENTS.md rule 18 puts a login in the list, so a login that cannot be
    // recorded did not happen.
    $this->app->bind(WritesAudit::class, fn (): WritesAudit => new class implements WritesAudit
    {
        public function write(
            string $action,
            string $subjectType,
            ?string $subjectId = null,
            ?int $tenantId = null,
            ?string $reason = null,
            array $context = [],
        ): void {
            throw new RuntimeException('no audit log');
        }
    });

    $response = $this->post('http://ots.test/sign-in', [
        'email' => 'signin@example.invalid',
        'password' => T9_PASSWORD,
    ]);

    $response->assertStatus(503)
        ->assertSee(SignInUnavailable::MESSAGE)
        // Never the refusal sentence: the password was right, and saying
        // otherwise would send somebody to retype a correct one.
        ->assertDontSee('not correct');

    expect(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});

it('signs out, clears the pending state and audits it', function (): void {
    $identity = t9SignInIdentity();

    $this->post('http://ots.test/sign-in', [
        'email' => 'signin@example.invalid',
        'password' => T9_PASSWORD,
    ])->assertRedirect('/sign-in/totp/enrol');

    $baseline = (int) DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->max('id');

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    $entries = t9SignInEntries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_OUT)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id)
        ->and($entries[0]->tenant_id)->toBeNull()
        // Only ever pending, so the entry is not attributed to the account: a
        // verified password is not a signed-in person (decision 0022 section 3).
        // The signed-in case is in SignOutTest.
        //
        // "Not a user actor" rather than "`system`", and that is the exact
        // claim: an unpinned entry falls through to the resolver's console
        // branch, and the suite runs with runningInConsole() true, so this row
        // stores `cli` where a real request stores `system`.
        ->and($entries[0]->actor_type)->not->toBe(ActorType::User)
        ->and($entries[0]->actor_id)->toBeNull()
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});

it('signs out with nothing signed in, and audits nothing', function (): void {
    $baseline = $this->landlordAuditBaseline;

    // Answering differently here would say whether a session existed.
    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect(t9SignInEntries($baseline))->toBe([]);
});

it('renders the screen to somebody who already holds a session', function (): void {
    $identity = t9SignInIdentity();

    // Signing in without the flow is the only way to be signed in during task
    // T9, which is the point of the task: the sign-in flow itself stops short of
    // the guard. From task T17 the session carries the stamps a real sign-in
    // would have left, or the session gate would end it on the way in and this
    // test would be about the gate (`Tests\Support\StampsSessions`).
    $this->signedInWithStamps($identity)->get('http://ots.test/sign-in')->assertOk()->assertSee('Sign in');
});

it('throws an existing session away before an attempt, and refuses a wrong password', function (): void {
    $identity = t9SignInIdentity();

    $this->signedInWithStamps($identity);

    $this->post('http://ots.test/sign-in', [
        'email' => 'signin@example.invalid',
        'password' => 'the wrong passphrase',
    ])->assertStatus(422);

    // The previous session does not survive a failed attempt from it.
    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});

it('accepts a correct password from an already-signed-in browser as an ordinary attempt', function (): void {
    $identity = t9SignInIdentity();

    $this->signedInWithStamps($identity);

    $this->post('http://ots.test/sign-in', [
        'email' => 'signin@example.invalid',
        'password' => T9_PASSWORD,
    ])->assertRedirect('/sign-in/totp/enrol');

    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe((int) $identity->id);
});

it('is reachable through the published contract and not only through the screen', function (): void {
    // The contract is the one name an application may use (decision 0014).
    expect(app(VerifiesCredentials::class))->toBeInstanceOf(VerifyCredentials::class);
});

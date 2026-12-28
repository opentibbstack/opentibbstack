<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\SignInController;
use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * One sign-out control, and it ends every session the account holds (MASTERPLAN
 * Phase 2 deliverable 13, decision 0026 sections 3 and 11, task T17).
 *
 * This is what closes the MASTERPLAN row that says signing out on one host ends
 * one session and nothing else. There is no session index: every signed-in
 * session carries the credential version it was opened against, raising that
 * number is what reaches the others, and the gate compares it on the next request
 * any of them makes.
 *
 * ## How "another browser" is expressed in a suite with one session
 *
 * The central and practice sessions in this suite are one attribute bag, so a
 * second browser cannot be held open beside the first. What a second browser
 * **is**, to this mechanism, is a session carrying the number the account had
 * before — so that is what is built here, with the stamps a real sign-in would
 * have left (`Tests\Support\StampsSessions`). The practice-host half, where the
 * session really was opened by a handoff, is in `PracticeSessionEndedTest`.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, StampsSessions::class);

it('raises the credential version, and audits it before this session ends', function (): void {
    [$identity] = $this->totpSignedIn();

    $before = $this->credentialVersion((int) $identity->id);
    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($this->credentialVersion((int) $identity->id))->toBe($before + 1)
        ->and($entries)->toHaveCount(2)
        // The revocation first, inside the transaction that raises the number, so
        // a landlord that cannot be written leaves every session standing rather
        // than revoking them with no record.
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSIONS_REVOKED)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id)
        ->and($entries[0]->tenant_id)->toBeNull()
        // No cause, no version number, no count of what was ended.
        ->and($entries[0]->context)->toBe([])
        // Not pinned: the person is still signed in at that instant, so
        // ActorResolver answers. Under the runner that is the `cli` actor,
        // because the resolver checks the console ahead of the guard and the
        // whole suite runs with runningInConsole() true — a property of the
        // runner, and the same one identity.handoff_issued already has.
        ->and($entries[0]->actor_type)->toBe(ActorType::Cli)
        ->and($entries[1]->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_OUT);
});

it('ends another session of the same account on its next request', function (): void {
    [$identity] = $this->totpSignedIn();

    $version = $this->credentialVersion((int) $identity->id);

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // The other browser: signed in, properly stamped, carrying the number the
    // account held a moment ago.
    $this->signedInWithStamps($identity, version: $version);

    $baseline = (int) AuditEntry::query()->max('id');

    $this->get('http://ots.test/account')->assertRedirect('/session-ended');

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        ->and($entries[0]->context)
        ->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_CREDENTIAL_VERSION])
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('ends the asking session too', function (): void {
    $this->totpSignedIn();

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // "Everywhere" that spares one host is not everywhere. There is no branch
    // that exempts the browser which asked.
    expect($this->app->make('auth')->guard()->check())->toBeFalse();

    $this->get('http://ots.test/account')->assertRedirect('/sign-in');
});

it('raises nothing from a session that has only ever been pending', function (): void {
    // Somebody who knows only the password must not be able to sign the owner out
    // of every practice and every device: that would turn a stolen password into
    // a denial of service against the person whose account it is.
    [$identity] = $this->totpEnrolled();

    $before = $this->credentialVersion((int) $identity->id);
    $baseline = (int) AuditEntry::query()->max('id');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($this->credentialVersion((int) $identity->id))->toBe($before)
        ->and($entries)->toHaveCount(1)
        // The pending end, unpinned — a verified password is not a signed-in
        // person, so no account becomes the actor. Under the runner that resolves
        // to `cli` rather than `system`, because ActorResolver checks the console
        // ahead of the guard and the whole suite runs with runningInConsole()
        // true; over a real HTTP request it is `system`. A property of the runner,
        // and the one `PendingWindowTest` already records.
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_OUT)
        ->and($entries[0]->actor_type)->toBe(ActorType::Cli)
        ->and($entries[0]->actor_id)->toBeNull();
});

it('raises nothing when nobody is signed in at all', function (): void {
    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect(AuditEntry::query()->where('id', '>', $baseline)->count())->toBe(0);
});

it('raises nothing from a session whose stamp is already behind the row', function (): void {
    // Already revoked by something else. There is nothing of this account's left
    // for it to end, and the gate ends each of its siblings on their own next
    // request in any case.
    [$identity] = $this->totpSignedIn();

    $this->staleByPasswordChange((int) $identity->id);

    $before = $this->credentialVersion((int) $identity->id);
    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($this->credentialVersion((int) $identity->id))->toBe($before)
        ->and($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_OUT);
});

it('is exempt from the gate, so a timed-out session can still sign out everywhere', function (): void {
    // The one exemption, by route name. Somebody whose central session went idle
    // and who presses "Sign out" must still end their practice sessions — and the
    // gate would otherwise have thrown the session away before the controller
    // could raise the version.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $before = $this->credentialVersion((int) $identity->id);

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect($this->credentialVersion((int) $identity->id))->toBe($before + 1);

    Carbon::setTestNow();
});

it('ends this session and says so when the others could not be ended', function (): void {
    [$identity] = $this->totpSignedIn();

    $before = $this->credentialVersion((int) $identity->id);

    // The audit log is what the revocation cannot happen without: the entry is
    // written inside the transaction that raises the number, so a write that
    // throws rolls the raise back with it.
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

    foreach ([SignInSession::class, VerifyCredentials::class, VerifiesCredentials::class] as $abstract) {
        $this->app->forgetInstance($abstract);
    }

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // Nothing was revoked, and the number proves it.
    expect($this->credentialVersion((int) $identity->id))->toBe($before)
        // But this session is gone regardless: a sign-out that left a verified
        // session standing because a database was unreachable is the one outcome
        // a sign-out must not have.
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();

    // And the person is told, in one sentence that never says why.
    $this->get('http://ots.test/sign-in')
        ->assertOk()
        ->assertSee(SignInController::SIGN_OUT_INCOMPLETE);
});

it('says nothing extra when the sign-out worked', function (): void {
    $this->totpSignedIn();

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    $this->get('http://ots.test/sign-in')
        ->assertOk()
        ->assertDontSee(SignInController::SIGN_OUT_INCOMPLETE);
});

it('is reachable through the published contract', function (): void {
    // The one name an application may use (decision 0014 section 2).
    expect(method_exists(VerifiesCredentials::class, 'signOutEverywhere'))->toBeTrue()
        ->and(app(VerifiesCredentials::class))->toBeInstanceOf(VerifyCredentials::class);
});

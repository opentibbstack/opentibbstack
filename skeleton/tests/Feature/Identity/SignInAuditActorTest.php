<?php

declare(strict_types=1);

use OpenTibbStack\Core\Audit\Actor;
use OpenTibbStack\Core\Contracts\CompletesSignIn;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\SignInUnavailable;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Who a sign-in entry is about (Phase 2 deliverable 5, decisions 0016 and 0022,
 * task T14).
 *
 * What this file proves: `identity.signed_in` carries the account as its actor,
 * labelled `identity:<id>` and never an email address; the entry is committed
 * before the guard is called, so an unwritable audit log signs nobody in; and
 * the entries task T14 did not claim — the password step and the factor steps —
 * still carry the `system` actor.
 *
 * ## Why the label is an id
 *
 * Decision 0022 section 2. An audit row is never updated, never re-wrapped
 * (decision 0016 section 2) and never pruned by design, so an address written
 * into `actor_label` is permanent personal data that no erasure path in OTS can
 * reach, while `actor_id` already answers every query the label cannot. The
 * released identities migration's docblock says the actor label uses the address;
 * that sentence is wrong from this task onward and AGENTS.md rule 23 forbids
 * editing a released migration, so decision 0022 is the record.
 *
 * ## Which branch of the resolver a test can reach
 *
 * The suite runs with `runningInConsole()` true, so the console branch answers
 * for every entry a feature test writes — unless the write is **pinned** to an
 * identity, which is checked first and is exactly what the sign-in path does.
 * That is why the assertions below work over real requests with nothing
 * rebound. The third branch, "ask the guard who is signed in", has no caller in
 * Phase 2 at all: the only audited write a signed-in session performs is its own
 * sign-out, and that one is pinned. Its behaviour is proved in
 * `packages/core/tests/Unit/ActorResolverTest.php`; what a feature test can add
 * is that the closure the provider wires really reports the signed-in id, which
 * is the last test here.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class);

/**
 * The audit entries written after a point, in order.
 *
 * @return list<AuditEntry>
 */
function t14Entries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

it('audits a completed sign-in under the account, by id', function (): void {
    [$identity] = $this->totpEnrolled();

    // Before the baseline, so that the code-set creation task T14 PR B now
    // requires is not one of the entries counted below: what is asserted here is
    // still that completing a sign-in writes exactly one entry.
    $this->recoveryCreate();

    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    $entries = t14Entries($baseline);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_IN)
        ->and($entry->subject_type)->toBe(SignInSession::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->id)
        // An identity belongs to the platform and not to a practice.
        ->and($entry->tenant_id)->toBeNull()
        ->and($entry->actor_type)->toBe(ActorType::User)
        ->and($entry->actor_id)->toBe((int) $identity->id)
        ->and($entry->actor_label)->toBe(Actor::USER_LABEL_PREFIX.$identity->id)
        // Which factor answered, resolved on the server from the pass.
        ->and($entry->context)->toBe(['second_factor' => 'totp']);
});

it('puts no address in any column of a sign-in entry', function (): void {
    [$identity] = $this->totpEnrolled('addressless');

    $this->recoveryCreate();

    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    $entry = t14Entries($baseline)[0];

    // Every column, read back through the casts, and the address is the one
    // thing none of them may hold (AGENTS.md rule 11, decision 0017). The label
    // is asserted as an exact string above; this is the net under it.
    foreach ($entry->getAttributes() as $value) {
        expect(is_string($value) ? $value : '')->not->toContain('addressless@example.invalid');
    }

    expect((string) $entry->actor_label)->not->toContain('@')
        ->and($identity->email)->toBe('addressless@example.invalid');
});

it('does not attribute the password step to the account', function (): void {
    // Task T14 deliberately left this entry alone: a correct password on its own
    // does not prove the person at the keyboard, and `subject_id` already names
    // the identity. The same holds for the factor entries, which are asserted in
    // TotpAuditTest and PasskeyAuditTest.
    //
    // The claim is "not a user actor" rather than "`system`", and that is not a
    // softer assertion — it is the exact one. The entry is not pinned, so the
    // resolver falls through to its console branch, and the whole suite runs
    // with `runningInConsole()` true, so what is stored here is `cli` with the
    // operating-system account. A real HTTP request stores `system`. Which of
    // those two it is is a fact about the process and not about the sign-in; the
    // fact about the sign-in is that `actor_id` is empty.
    $identity = $this->totpIdentity('password-step');

    $baseline = (int) AuditEntry::query()->max('id');

    $this->totpSignIn('password-step');

    $entries = t14Entries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(VerifyCredentials::AUDIT_ACTION_VERIFIED)
        ->and($entries[0]->actor_type)->not->toBe(ActorType::User)
        ->and($entries[0]->actor_id)->toBeNull()
        ->and($entries[0]->actor_label)->not->toContain(Actor::USER_LABEL_PREFIX)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id);
});

it('signs nobody in when the sign-in cannot be audited', function (): void {
    $this->totpEnrolled();

    // With the real writer still in place: the missing-codes refusal is decided
    // before the entry is attempted, so without a set this would never reach the
    // write it is about.
    $this->recoveryCreate();

    // The audit log is the one thing allowed to fail a sign-in: rule 18 says a
    // login writes an entry, so the honest outcome of an unwritable log is that
    // nothing happened. The entry is attempted before the guard is called, which
    // is what makes "nobody is signed in" true rather than cleaned up after.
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
            throw new RuntimeException('the landlord audit table is unreachable');
        }
    });

    // The sign-in path was already built by the requests above, with the real
    // writer in it, so the two singletons are dropped and rebuilt around the
    // fake. Binding alone would have rebound nothing.
    $this->app->forgetInstance(SignInSession::class);
    $this->app->forgetInstance(CompletesSignIn::class);

    $this->post('http://ots.test/sign-in/continue')
        ->assertStatus(503)
        ->assertSee(SignInUnavailable::MESSAGE);

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('reports the signed-in id to the audit actor resolver', function (): void {
    // The wiring the provider hands the resolver as a closure, over a real
    // sign-in. It is the one part of the third branch a feature test can prove:
    // the branch itself is unit-tested, and nothing in Phase 2 writes an audited
    // entry from a signed-in session except its own sign-out, which is pinned.
    [$identity] = $this->totpSignedIn();

    expect($this->app->make(SignInSession::class)->signedInIdentityId())->toBe((int) $identity->id);

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect($this->app->make(SignInSession::class)->signedInIdentityId())->toBeNull();
});

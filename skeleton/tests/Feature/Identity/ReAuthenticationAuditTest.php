<?php

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\ReAuthenticates;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\ReAuthentication;
use OpenTibbStack\Core\Identity\ReAuthenticationUnavailable;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Identity\VerifyTotp;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * What a confirmation writes, and what a refused one does not (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 13, task T17 PR B).
 *
 * One action, `identity.reauthenticated`, carrying which **kind** of factor
 * answered and nothing else. No secret, no code, no credential id, no label, no
 * step, no counter and no window value reaches any column (AGENTS.md rules 11 and
 * 12), `tenant_id` is null because an identity belongs to the platform and not to
 * a practice, and the actor is not pinned — the person is signed in, so
 * `Audit\ActorResolver` resolves them from the guard, which under this runner is
 * the `cli` actor for the reason `identity.handoff_issued` and
 * `identity.sessions_revoked` already are.
 *
 * **A refused confirmation writes nothing**, which is deliberate and not an
 * oversight: an append-only table that is never pruned by design, reachable
 * without a rate limit, is an unbounded growth path. Task T18 owns the bounded
 * failed-attempt record.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, PasskeyFixtures::class);

/**
 * The entries written since a watermark, in order.
 *
 * @return list<AuditEntry>
 */
function t17bEntries(int $floor): array
{
    return AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get()->all();
}

it('writes one entry naming the factor kind, and nothing else', function (): void {
    [$identity, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $floor = (int) AuditEntry::query()->max('id');

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(303);

    $entries = t17bEntries($floor);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(ReAuthentication::AUDIT_ACTION)
        ->and($entries[0]->action)->toBe('identity.reauthenticated')
        ->and($entries[0]->subject_type)->toBe(ReAuthentication::AUDIT_SUBJECT)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id)
        ->and($entries[0]->tenant_id)->toBeNull()
        ->and($entries[0]->context)->toBe(['second_factor' => VerifyTotp::SECOND_FACTOR]);
});

it('writes the same entry for a passkey, naming the kind and not the credential', function (): void {
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled('audited', 'A label nobody should see');

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $floor = (int) AuditEntry::query()->max('id');

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => $authenticator->assert(
            $this->recentChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 12,
            userHandle: (string) $identityId,
        ),
    ])->assertOk();

    $entries = t17bEntries($floor);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(ReAuthentication::AUDIT_ACTION)
        ->and($entries[0]->subject_id)->toBe((string) $identityId)
        ->and($entries[0]->tenant_id)->toBeNull()
        ->and($entries[0]->context)->toBe(['second_factor' => VerifyPasskey::SECOND_FACTOR]);
});

it('writes nothing for a refused code', function (string $case, string $code): void {
    [, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $submitted = $code === 'wrong' ? $this->totpCode($secret, 3) : $code;

    $floor = (int) AuditEntry::query()->max('id');

    $this->post(self::HOST.'/re-authenticate', ['code' => $submitted])->assertStatus(422);

    expect(t17bEntries($floor))->toBe([])
        ->and($case)->toBeString();
})->with([
    ['a wrong code', 'wrong'],
    ['a value that is not six digits', 'abcdef'],
    ['an empty value', ''],
]);

it('writes nothing for the code that just signed somebody in', function (): void {
    // The replay path: the conditional UPDATE affects nothing, so the entry is
    // rolled back with it rather than written beside a write that did not happen.
    [, $secret] = $this->totpSignedIn();

    $floor = (int) AuditEntry::query()->max('id');

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(422);

    expect(t17bEntries($floor))->toBe([]);
});

it('writes nothing for a refused assertion', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $floor = (int) AuditEntry::query()->max('id');

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => '{"id":"nope"}'])
        ->assertStatus(422);

    expect(t17bEntries($floor))->toBe([]);
});

it('records a counter regression, which is the one audited refusal', function (): void {
    // It survives on this surface for the reason it exists on the sign-in one:
    // reaching it needs a valid signature over a live challenge with the
    // credential's own private key, so it is bounded by possession of that key,
    // and the Phase 4 security dashboard reads it.
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    // One accepted confirmation at a high counter.
    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();
    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => $authenticator->assert(
            $this->recentChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 40,
            userHandle: (string) $identityId,
        ),
    ])->assertOk();

    // And then one at a lower one, which is what a cloned credential looks like.
    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $floor = (int) AuditEntry::query()->max('id');

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => $authenticator->assert(
            $this->recentChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 5,
            userHandle: (string) $identityId,
        ),
    ])->assertStatus(422);

    $entries = t17bEntries($floor);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(VerifyPasskey::AUDIT_ACTION_COUNTER_REGRESSED)
        ->and($entries[0]->context)->toBe(['second_factor' => VerifyPasskey::SECOND_FACTOR]);
});

it('records no pass when the confirmation could not be audited', function (): void {
    // Rule 18 and `AuditLog`: an audited change that commits while its entry does
    // not is what the rule forbids. So the transaction rolls back, the step is not
    // spent, the pass is not recorded, and the person is told the platform could
    // not do it rather than that their code was wrong.
    [$identity, $secret] = $this->totpSignedIn();

    $before = session()->get(RecentFactor::AT_KEY);

    $this->travel(2 * Totp::PERIOD)->seconds();

    $step = $this->totpStep();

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

    $this->app->forgetInstance(ReAuthentication::class);
    $this->app->forgetInstance(ReAuthenticates::class);

    $code = $this->totpCode($secret);

    $this->post(self::HOST.'/re-authenticate', ['code' => $code])
        ->assertStatus(503)
        ->assertSee(ReAuthenticationUnavailable::MESSAGE);

    // The pass is untouched, so nothing was bought by the failure, and the step
    // was not spent either: the transaction that would have written it rolled
    // back with the entry.
    expect(session()->get(RecentFactor::AT_KEY))->toBe($before)
        ->and($this->totpFactor((int) $identity->id)?->last_step)->not->toBe($step);
});

it('does not answer a correct code with "that code is not correct"', function (): void {
    // The probe for the sentence above: the 503 page carries the confirmation's
    // own message and never the sign-in one, which would say signing in is
    // unavailable to somebody who is already signed in.
    expect(ReAuthenticationUnavailable::MESSAGE)
        ->toContain('Confirming is temporarily unavailable')
        ->and(ReAuthenticationUnavailable::MESSAGE)->not->toContain('Signing in');
});

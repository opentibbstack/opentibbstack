<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Identity\ResetIdentityFactors;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * ots:reset-identity-factors (Phase 2 deliverable 5, decision 0023 section 9,
 * task T14).
 *
 * The debt decisions 0020 and 0021 both record: "no operator command clears a
 * factor", and "turning passkeys off while an identity holds only passkeys leaves
 * that person unable to complete sign-in without an operator".
 *
 * What this file proves: the conversation (an id or a hidden address prompt, a
 * required reason, a typed confirmation, no non-interactive form), the write (all
 * of it or none of it, under a lock, with the password taken away), and the audit
 * entry (the counts that were really deleted, the reason, and nothing about the
 * person).
 *
 * What it deliberately does not prove is whether the terminal really hides the
 * prompted address: Laravel's command tester answers `secret()` from a script and
 * never touches a terminal, which is the limit `SetIdentityPasswordCommandTest`
 * already records for the password. That is a manual check.
 *
 * Audit assertions count after $this->landlordAuditBaseline.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class, RecoveryFixtures::class);

beforeEach(function (): void {
    // Every test here needs a passkey to remove, and the host that can run a
    // ceremony is this trait's canonical one.
    $this->enablePasskeys();
});

it('is registered', function (): void {
    expect(array_keys(Artisan::all()))->toContain('ots:reset-identity-factors');
});

it('refuses to run without an interactive terminal', function (): void {
    $identity = $this->totpIdentity();

    $this->artisan('ots:reset-identity-factors', [
        '--id' => (string) $identity->id,
        '--reason' => 'A ticket.',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('needs an interactive terminal')
        ->assertFailed();

    expect($this->credentialVersion((int) $identity->id))->toBe(2);
});

it('removes every factor, takes the password away and raises the version', function (): void {
    [$identityId, $codes] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    $before = $this->credentialVersion($identityId);

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsQuestion('Reason for this reset', 'Lost phone, ticket OTS-1.')
        ->expectsQuestion(sprintf('Type the identity id [%d] to confirm this reset', $identityId), (string) $identityId)
        ->expectsOutputToContain('reset')
        ->assertSuccessful();

    expect(TotpFactor::query()->where('identity_id', $identityId)->first())->toBeNull()
        ->and(PasskeyFactor::query()->where('identity_id', $identityId)->count())->toBe(0)
        ->and($this->recoveryCodeRows($identityId))->toBe([])
        ->and(DB::connection(LandlordMigrations::CONNECTION)
            ->table(Identity::TABLE)
            ->where('id', $identityId)
            ->value('password'))->toBeNull()
        ->and($this->credentialVersion($identityId))->toBe($before + 1)
        ->and($codes)->toHaveCount(RecoveryCode::SET_SIZE);
});

it('audits one entry with the counts that were really deleted', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    // One passkey is removed between the printed summary and the confirmation,
    // standing in for anything that moves in that window. The audit entry counts
    // what the DELETEs affected, not what the summary said.
    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsOutputToContain('1 authenticator, 1 passkeys and 10 unused recovery codes')
        ->expectsQuestion('Reason for this reset', 'Lost phone, ticket OTS-1.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $identityId),
            (string) $identityId,
        )
        ->assertSuccessful();

    $entry = AuditEntry::query()
        ->where('id', '>', $this->landlordAuditBaseline)
        ->where('action', ResetIdentityFactors::AUDIT_ACTION_RESET)
        ->orderByDesc('id')
        ->first();

    expect($entry)->not->toBeNull()
        ->and($entry?->subject_type)->toBe(ResetIdentityFactors::AUDIT_SUBJECT)
        ->and($entry?->subject_id)->toBe((string) $identityId)
        ->and($entry?->tenant_id)->toBeNull()
        ->and($entry?->reason)->toBe('Lost phone, ticket OTS-1.')
        ->and($entry?->context)->toBe([
            'totp' => 1,
            'passkeys' => 1,
            'recovery_codes' => RecoveryCode::SET_SIZE,
        ]);
});

it('counts what it deleted rather than what it printed', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    // The row vanishes between the summary and the write, which is the case
    // decision 0023 section 9 is about. The entry has to say one passkey went,
    // because one did.
    DB::connection(LandlordMigrations::CONNECTION)
        ->table(RecoveryCodeFactor::TABLE)
        ->where('identity_id', $identityId)
        ->delete();

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $identityId),
            (string) $identityId,
        )
        ->assertSuccessful();

    $entry = AuditEntry::query()
        ->where('id', '>', $this->landlordAuditBaseline)
        ->where('action', ResetIdentityFactors::AUDIT_ACTION_RESET)
        ->orderByDesc('id')
        ->first();

    expect($entry?->context)->toBe(['totp' => 1, 'passkeys' => 1, 'recovery_codes' => 0]);
});

it('puts no address, label or code in the entry or the output', function (): void {
    [$identityId, $codes] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $identityId),
            (string) $identityId,
        )
        ->doesntExpectOutputToContain('example.invalid')
        ->doesntExpectOutputToContain('A key')
        ->doesntExpectOutputToContain(str_replace(' ', '', $codes[0]))
        ->assertSuccessful();

    $raw = DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->where('id', '>', $this->landlordAuditBaseline)
        ->get()
        ->all();

    $encoded = json_encode($raw);

    expect($encoded)->not->toContain('example.invalid')
        ->and($encoded)->not->toContain(str_replace(' ', '', $codes[0]))
        ->and($encoded)->not->toContain($this->selectorOf($codes[0]));
});

it('refuses an id that is not a positive whole number', function (string $id): void {
    $this->artisan('ots:reset-identity-factors', ['--id' => $id])
        ->expectsOutputToContain('positive whole number')
        ->assertFailed();
})->with(['0', 'twelve', '-1', '1.5', '1 2']);

it('refuses an address no account holds, saying nothing about it', function (): void {
    $this->artisan('ots:reset-identity-factors')
        ->expectsQuestion('Email address', 'nobody@example.invalid')
        ->expectsOutputToContain('No account was found for that address')
        ->doesntExpectOutputToContain('nobody@example.invalid')
        ->assertFailed();
});

it('answers a value that is not an address the same way', function (): void {
    // The same sentence, so a terminal's scrollback is not an
    // account-existence oracle.
    $this->artisan('ots:reset-identity-factors')
        ->expectsQuestion('Email address', 'not an address')
        ->expectsOutputToContain('No account was found for that address')
        ->assertFailed();
});

it('finds the account by a prompted address', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    $this->artisan('ots:reset-identity-factors')
        ->expectsQuestion('Email address', 'totp@example.invalid')
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $identityId),
            (string) $identityId,
        )
        ->assertSuccessful();

    expect(TotpFactor::query()->where('identity_id', $identityId)->first())->toBeNull();
});

it('does not ask for an address when --id is given', function (): void {
    $identity = $this->totpIdentity();

    // No `expectsQuestion('Email address', …)`: an unanswered expectation would
    // fail the test, so this passing is the assertion.
    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identity->id])
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', (int) $identity->id),
            (string) $identity->id,
        )
        ->assertSuccessful();
});

it('refuses a missing reason, and changes nothing', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsQuestion('Reason for this reset', '')
        ->expectsOutputToContain('A reason is required')
        ->assertFailed();

    expect(TotpFactor::query()->where('identity_id', $identityId)->first())->not->toBeNull()
        ->and($this->unusedRecoveryCodes($identityId))->toBe(RecoveryCode::SET_SIZE);
});

it('refuses a reason that is a document rather than a sentence', function (): void {
    $identity = $this->totpIdentity();

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identity->id])
        ->expectsQuestion('Reason for this reset', str_repeat('a', 1001))
        ->expectsOutputToContain('is a sentence, not a document')
        ->assertFailed();
});

it('refuses a mistyped confirmation, and changes nothing', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    $before = $this->credentialVersion($identityId);

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $identityId),
            (string) ($identityId + 1),
        )
        ->expectsOutputToContain('not the identity id that was asked for')
        ->assertFailed();

    expect(TotpFactor::query()->where('identity_id', $identityId)->first())->not->toBeNull()
        ->and(PasskeyFactor::query()->where('identity_id', $identityId)->count())->toBe(1)
        ->and($this->unusedRecoveryCodes($identityId))->toBe(RecoveryCode::SET_SIZE)
        ->and($this->credentialVersion($identityId))->toBe($before);
});

it('locks the identity row before it deletes anything', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    $statements = [];

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        function (object $query) use (&$statements): void {
            if (is_string($query->sql)) {
                $statements[] = strtolower($query->sql);
            }
        },
    );

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $identityId),
            (string) $identityId,
        )
        ->assertSuccessful();

    $lock = null;
    $firstDelete = null;

    foreach ($statements as $index => $sql) {
        if ($lock === null && str_contains($sql, Identity::TABLE) && str_contains($sql, 'for update')) {
            $lock = $index;
        }

        if ($firstDelete === null && str_starts_with($sql, 'delete from')) {
            $firstDelete = $index;
        }
    }

    expect($lock)->not->toBeNull()
        ->and($firstDelete)->not->toBeNull()
        ->and($lock)->toBeLessThan($firstDelete);
});

it('refuses an identity that is not there', function (): void {
    $identity = $this->totpIdentity();

    $missing = (int) $identity->id + 10_000;

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $missing])
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $missing),
            (string) $missing,
        )
        ->expectsOutputToContain(sprintf('There is no identity [%d]', $missing))
        ->assertFailed();
});

it('lands on a session that is in the middle of signing in', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
        ->expectsQuestion('Reason for this reset', 'A ticket.')
        ->expectsQuestion(
            sprintf('Type the identity id [%d] to confirm this reset', $identityId),
            (string) $identityId,
        )
        ->assertSuccessful();

    // The session is still pending and still holds a pass; the Continue POST
    // refuses it and ends it, because the credential version has moved.
    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('writes nothing when the transaction fails', function (): void {
    [$identityId] = $this->fullyEnrolled(self::PASSKEY_HOST, self::PASSKEY_ORIGIN);

    // The audit write is inside the transaction, so a writer that throws rolls
    // the deletions back with it: all of it, or none of it.
    $this->app->bind(
        WritesAudit::class,
        fn (): WritesAudit => new class implements WritesAudit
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
        },
    );

    $this->app->forgetInstance(ResetIdentityFactors::class);

    try {
        $this->artisan('ots:reset-identity-factors', ['--id' => (string) $identityId])
            ->expectsQuestion('Reason for this reset', 'A ticket.')
            ->expectsQuestion(
                sprintf('Type the identity id [%d] to confirm this reset', $identityId),
                (string) $identityId,
            )
            ->run();
    } catch (RuntimeException) {
        // The exception is the point: it is not swallowed into a success.
    }

    expect(TotpFactor::query()->where('identity_id', $identityId)->first())->not->toBeNull()
        ->and(PasskeyFactor::query()->where('identity_id', $identityId)->count())->toBe(1)
        ->and($this->unusedRecoveryCodes($identityId))->toBe(RecoveryCode::SET_SIZE)
        ->and(DB::connection(LandlordMigrations::CONNECTION)
            ->table(Identity::TABLE)
            ->where('id', $identityId)
            ->value('password'))->not->toBeNull();
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\IdentityPasswordRefusal;
use OpenTibbStack\Core\Identity\IdentityPasswordRefused;
use OpenTibbStack\Core\Identity\PasswordInput;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Identity\VerifyTotp;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * ots:set-identity-password: the first credential (Phase 2 deliverable 3,
 * decisions 0004, 0016 and 0017, task T9).
 *
 * CreateIdentity writes `password = null` and records the debt this pays: "an
 * identity created here cannot sign in, and until task T9 ships sign-in *and* a
 * way to set a first password, nothing can give it one."
 *
 * What is proved here: the conversation (an id argument, a password prompted
 * twice, no echo of either), the edge checks, the audit entry, and that the
 * stored value is a hash that verifies. What is deliberately not proved is
 * whether the terminal really hides the typed password — Laravel's command
 * tester answers `secret()` from a script and never touches a terminal, so that
 * is a manual check on Windows and is recorded as one in the task report.
 *
 * Passwords in this file are committed fixtures and are therefore not
 * credentials for anything: they protect accounts that exist for one test inside
 * one rolled-back transaction.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs. Audit assertions read
 * $this->landlordAuditBaseline and never an absolute count.
 */

uses(RollsBackLandlordRows::class);

/**
 * One identity with no password, created the way an operator creates one.
 */
function t9Identity(string $local = 'max', AccountType $type = AccountType::PracticeUser): Identity
{
    return app(CreateIdentity::class)->create($local.'+t9@example.invalid', $type);
}

/**
 * The stored password column, straight off the connection rather than through
 * the model, which hides it.
 */
function t9StoredPassword(int $identityId): ?string
{
    $value = DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identityId)
        ->value('password');

    return is_string($value) ? $value : null;
}

/**
 * The audit entries this test wrote, in order.
 *
 * @return list<AuditEntry>
 */
function t9Entries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

it('is registered', function (): void {
    expect(array_keys(Artisan::all()))->toContain('ots:set-identity-password');
});

it('sets a password, audits it, and never echoes the value', function (): void {
    $identity = t9Identity();
    $password = 'correct horse battery';

    expect(t9StoredPassword((int) $identity->id))->toBeNull();

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', $password)
        ->expectsQuestion('Password again', $password)
        ->expectsOutputToContain('now has a password')
        ->doesntExpectOutputToContain($password)
        ->assertSuccessful();

    $stored = t9StoredPassword((int) $identity->id);

    expect($stored)->toBeString()
        // A hash, not the password, and one the framework recognises.
        ->and($stored)->not->toBe($password)
        ->and(Hash::check($password, (string) $stored))->toBeTrue();
});

it('writes one audit entry naming the row by id and no address', function (): void {
    $identity = t9Identity();
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsQuestion('Password again', 'correct horse battery')
        ->assertSuccessful();

    // Two entries: identity.created from the fixture above, then this one.
    $entries = t9Entries($baseline);
    $entry = $entries[count($entries) - 1];

    expect($entry->action)->toBe(SetIdentityPassword::AUDIT_ACTION_SET)
        ->and($entry->subject_type)->toBe(SetIdentityPassword::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->id)
        // An identity belongs to the platform, not to a practice.
        ->and($entry->tenant_id)->toBeNull()
        ->and($entry->context)->toBe(['credential' => SetIdentityPassword::CREDENTIAL_SET]);

    // No address and no credential in any column of the entry, encrypted or
    // plain (decisions 0016 and 0017, AGENTS.md rule 11).
    $raw = DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->where('id', $entry->id)
        ->first();

    expect(json_encode($raw))->not->toContain('example.invalid')
        ->and(json_encode($raw))->not->toContain('correct horse battery');
});

it('refuses a password that does not match its confirmation', function (): void {
    $identity = t9Identity();

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsQuestion('Password again', 'correct horse batteries')
        ->expectsOutputToContain('do not match')
        ->assertFailed();

    expect(t9StoredPassword((int) $identity->id))->toBeNull();
});

it('refuses a password the platform will not store, by case', function (
    string $password,
    string $expected,
): void {
    $identity = t9Identity();
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', $password)
        ->expectsOutputToContain($expected)
        ->assertFailed();

    expect(t9StoredPassword((int) $identity->id))->toBeNull()
        // One entry only: identity.created from the fixture. A refusal that
        // reached nothing writes nothing.
        ->and(count(t9Entries($baseline)))->toBe(1);
})->with([
    'blank' => ['', 'A password is required'],
    'eleven characters' => ['elevenchars', 'the shortest allowed is '.PasswordInput::MIN_CHARACTERS],
    'a NUL byte' => ["twelve chars\0here", 'holds a NUL byte'],
    'invalid UTF-8' => ["twelve chars\xB1\x31", 'not valid UTF-8'],
    'seventy-three bytes' => [
        'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        'bcrypt compares the first '.PasswordInput::MAX_BYTES,
    ],
]);

it('reports the measurement for a length refusal and never the value', function (): void {
    $identity = t9Identity();

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', 'shortpass')
        ->expectsOutputToContain('is 9 characters')
        ->doesntExpectOutputToContain('shortpass')
        ->assertFailed();
});

it('refuses an id that is not a positive whole number', function (string $id): void {
    $this->artisan('ots:set-identity-password', ['id' => $id])
        ->expectsOutputToContain('is a positive whole number')
        ->assertFailed();
})->with(['twelve', '0', '-1', '1.5', '']);

it('refuses an identity that does not exist, naming the id and nothing else', function (): void {
    // A high id rather than a literal low one: ids climb across a run and this
    // file must not assert one it was given.
    $missing = (int) DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->max('id') + 1_000_000;

    $this->artisan('ots:set-identity-password', ['id' => (string) $missing])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsQuestion('Password again', 'correct horse battery')
        ->expectsOutputToContain('There is no identity ['.$missing.']')
        ->assertFailed();
});

it('refuses to run without an interactive terminal', function (): void {
    $identity = t9Identity();

    $this->artisan('ots:set-identity-password', [
        'id' => (string) $identity->id,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('needs an interactive terminal')
        ->assertFailed();

    expect(t9StoredPassword((int) $identity->id))->toBeNull();
});

it('replaces an existing password and audits it the same way', function (): void {
    $identity = t9Identity();

    app(SetIdentityPassword::class)->set((int) $identity->id, 'correct horse battery');

    $first = t9StoredPassword((int) $identity->id);
    $baseline = $this->landlordAuditBaseline;

    app(SetIdentityPassword::class)->set((int) $identity->id, 'a different passphrase');

    $entries = t9Entries($baseline);

    expect(t9StoredPassword((int) $identity->id))->not->toBe($first)
        ->and(Hash::check('a different passphrase', (string) t9StoredPassword((int) $identity->id)))->toBeTrue()
        ->and($entries[count($entries) - 1]->action)->toBe(SetIdentityPassword::AUDIT_ACTION_SET)
        // The entry does not say that a password was replaced rather than set:
        // that is a fact about somebody's credential and no deliverable needs it.
        ->and($entries[count($entries) - 1]->context)
        ->toBe(['credential' => SetIdentityPassword::CREDENTIAL_SET]);
});

/**
 * One authenticator row for an identity, confirmed or not.
 */
function t9Factor(int $identityId, bool $confirmed): TotpFactor
{
    $factor = new TotpFactor;

    $factor->forceFill([
        'identity_id' => $identityId,
        'key_ref' => null,
        'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
        'confirmed_at' => $confirmed ? now() : null,
        'last_step' => null,
    ]);

    $factor->save();

    return $factor;
}

it('raises the credential version, so a pending sign-in has to start again', function (): void {
    // Task T14, decision 0023 section 7. Taking the password away closes the next
    // sign-in and does nothing about a session already standing, which is good
    // for another ten minutes; this is what closes that window.
    $identity = t9Identity();

    $before = DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->value('credential_version');

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsQuestion('Password again', 'correct horse battery')
        ->expectsOutputToContain('has to start again')
        ->assertSuccessful();

    $after = DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->value('credential_version');

    expect((int) $after)->toBe((int) $before + 1);
});

it('discards an unconfirmed authenticator enrolment, and audits it', function (): void {
    // Decision 0023 section 8: a row with a null `confirmed_at` is a secret that
    // was **shown**, and whoever held the old password may have been the one it
    // was shown to.
    $identity = t9Identity();

    t9Factor((int) $identity->id, confirmed: false);

    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsQuestion('Password again', 'correct horse battery')
        ->assertSuccessful();

    expect(TotpFactor::query()->where('identity_id', $identity->id)->first())->toBeNull();

    $discarded = array_values(array_filter(
        t9Entries($baseline),
        static fn (AuditEntry $entry): bool => $entry->action === VerifyTotp::AUDIT_ACTION_ENROLMENT_DISCARDED,
    ));

    expect($discarded)->toHaveCount(1)
        ->and($discarded[0]->subject_id)->toBe((string) $identity->id)
        // The console actor here, unlike the copy `VerifyPasskey` writes from a
        // pending session: one action, two actors, told apart by `actor_type`.
        ->and($discarded[0]->actor_type)->toBe(ActorType::Cli);
});

it('leaves a confirmed authenticator alone', function (): void {
    // A working second factor, which only ots:reset-identity-factors removes —
    // with a reason and a typed confirmation.
    $identity = t9Identity();

    t9Factor((int) $identity->id, confirmed: true);

    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsQuestion('Password again', 'correct horse battery')
        ->assertSuccessful();

    expect(TotpFactor::query()->where('identity_id', $identity->id)->first()?->isConfirmed())->toBeTrue()
        ->and(array_filter(
            t9Entries($baseline),
            static fn (AuditEntry $entry): bool => $entry->action === VerifyTotp::AUDIT_ACTION_ENROLMENT_DISCARDED,
        ))->toBe([]);
});

it('locks the identity row before it touches a factor row', function (): void {
    // One lock order across the whole identity path (decision 0023 section 6), so
    // this cannot deadlock against an enrolment or a code creation holding the
    // same row.
    $identity = t9Identity();

    t9Factor((int) $identity->id, confirmed: false);

    $statements = [];

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        function (object $query) use (&$statements): void {
            if (is_string($query->sql)) {
                $statements[] = strtolower($query->sql);
            }
        },
    );

    $this->artisan('ots:set-identity-password', ['id' => (string) $identity->id])
        ->expectsQuestion('Password', 'correct horse battery')
        ->expectsQuestion('Password again', 'correct horse battery')
        ->assertSuccessful();

    $lock = null;
    $factorWrite = null;

    foreach ($statements as $index => $sql) {
        if ($lock === null && str_contains($sql, Identity::TABLE) && str_contains($sql, 'for update')) {
            $lock = $index;
        }

        if ($factorWrite === null && str_contains($sql, TotpFactor::TABLE) && str_starts_with($sql, 'delete')) {
            $factorWrite = $index;
        }
    }

    expect($lock)->not->toBeNull()
        ->and($factorWrite)->not->toBeNull()
        ->and($lock)->toBeLessThan($factorWrite);
});

it('checks the password again inside the writer, whatever the caller asked', function (): void {
    $identity = t9Identity();

    $refusal = null;

    try {
        app(SetIdentityPassword::class)->set((int) $identity->id, 'short');
    } catch (IdentityPasswordRefused $thrown) {
        $refusal = $thrown;
    }

    expect($refusal)->toBeInstanceOf(IdentityPasswordRefused::class)
        ->and($refusal?->refusal)->toBe(IdentityPasswordRefusal::PasswordRefused)
        // The case is named; the value never is.
        ->and($refusal?->getMessage())->toContain('too_short')
        ->and($refusal?->getMessage())->not->toContain('short"')
        ->and(t9StoredPassword((int) $identity->id))->toBeNull();
});

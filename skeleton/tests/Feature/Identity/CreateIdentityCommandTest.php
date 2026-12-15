<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\CreateIdentityCommand;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * ots:create-identity, the first thing that ever writes the identities table
 * (Phase 2 deliverable 1, decisions 0004, 0016 and 0017, task T2a).
 *
 * This file covers the conversation and the audit entry. The duplicate reporting
 * and the proof that no address reaches a log line are in
 * CreateIdentityDuplicateTest; the edge checks on the address are in
 * IdentityEmailInputTest; the set-once rule is in AccountTypeSetOnceTest.
 *
 * Addresses are under reserved example domains, which can never route anywhere.
 * The account type is tier C (decision 0005) and is safe in a committed fixture,
 * unlike the address beside it (decision 0017, AGENTS.md rule 11).
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * {@see RollsBackLandlordRows} needs. Audit assertions read
 * $this->landlordAuditBaseline and never an absolute count.
 */

uses(RollsBackLandlordRows::class);

/**
 * The audit entries this test wrote, in order.
 *
 * @return list<AuditEntry>
 */
function t2aEntries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

/**
 * The stored row for one address, straight off the connection.
 */
function t2aRow(string $address): ?object
{
    return DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('email', $address)
        ->first();
}

it('is registered', function (): void {
    expect(array_keys(Artisan::all()))->toContain('ots:create-identity');
});

it('creates an identity of every account type the platform names', function (AccountType $type): void {
    $address = 'max+'.$type->value.'@example.invalid';

    $this->artisan('ots:create-identity', ['type' => $type->value])
        ->expectsQuestion('Email address', $address)
        ->expectsOutputToContain('created as ['.$type->value.']')
        // The address is never echoed back: a terminal is scrollback and CI
        // output, which is the kind of place AGENTS.md rule 11 names.
        ->doesntExpectOutputToContain($address)
        ->doesntExpectOutputToContain('example.invalid')
        ->assertExitCode(CreateIdentityCommand::SUCCESS);

    $row = t2aRow($address);

    expect($row)->not->toBeNull()
        ->and($row->account_type)->toBe($type->value)
        // Task T2a sets no password. The column is nullable for exactly this
        // case, and credentials arrive with task T9.
        ->and($row->password)->toBeNull();
})->with(AccountType::cases());

it('normalises the address it stores', function (): void {
    // One normalisation for the write and for every lookup (decision 0017). The
    // address is typed with surrounding ASCII whitespace and in mixed case, which
    // is what a paste into a terminal looks like.
    $this->artisan('ots:create-identity', ['type' => AccountType::PracticeUser->value])
        ->expectsQuestion('Email address', "  Max@Example.Invalid \n")
        ->assertExitCode(CreateIdentityCommand::SUCCESS);

    expect(t2aRow('max@example.invalid'))->not->toBeNull()
        ->and(Identity::query()->forEmail('MAX@EXAMPLE.INVALID')->exists())->toBeTrue();
});

it('refuses an account type the platform does not name, before it asks for anything', function (): void {
    // Checked before the prompt deliberately: there is no point asking a person
    // to type an address for an account type that does not exist. A question the
    // command never asks is a question this expectation would fail on.
    $this->artisan('ots:create-identity', ['type' => 'superuser'])
        ->expectsOutputToContain('There is no account type [superuser]')
        ->expectsOutputToContain(AccountType::PlatformAdmin->value)
        ->expectsOutputToContain(AccountType::ThirdParty->value)
        ->expectsOutputToContain('Nothing was created')
        ->assertExitCode(CreateIdentityCommand::FAILURE);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)
        ->where('account_type', 'superuser')->exists())->toBeFalse();
});

it('refuses the prose spelling of an account type', function (): void {
    // MASTERPLAN and decision 0004 write the types with spaces and the stored
    // form is hyphenated. The column itself would accept 'practice user' — it
    // fits in 16 characters — so the refusal has to happen here.
    $this->artisan('ots:create-identity', ['type' => 'practice user'])
        ->expectsOutputToContain('There is no account type [practice user]')
        ->assertExitCode(CreateIdentityCommand::FAILURE);
});

it('refuses to run without an interactive terminal', function (): void {
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:create-identity', [
        'type' => AccountType::PracticeUser->value,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('needs an interactive terminal')
        ->expectsOutputToContain('decision 0017')
        // The same correction task T12 made to ots:create-tenant's wording: App
        // code cannot call the writer, because CoreInternal is unreachable from
        // every App layer (decision 0014 section 4).
        ->expectsOutputToContain('App code cannot')
        ->expectsOutputToContain('decision 0014')
        ->assertExitCode(CreateIdentityCommand::FAILURE);

    // Nothing was attempted, so nothing is audited either — the reading
    // ChangeTenantState gives a refusal that attempted nothing.
    expect(t2aEntries($baseline))->toBe([]);
});

it('audits the creation in one entry, carrying no address in any column', function (): void {
    // A local part nothing else in the row could hold. 'max' would also appear in
    // actor_label on a machine whose operating-system account is called that, so
    // the probe has to be distinctive rather than realistic.
    $address = 'p2t2a-probe@example.invalid';
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:create-identity', ['type' => AccountType::Patient->value])
        ->expectsQuestion('Email address', $address)
        ->assertExitCode(CreateIdentityCommand::SUCCESS);

    $entries = t2aEntries($baseline);
    $row = t2aRow($address);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    // All twelve columns AuditLog fills, so that "no address anywhere" is a
    // statement about the whole row and not about the ones a reader remembered.
    expect($entry->occurred_at)->not->toBeNull()
        ->and($entry->action)->toBe(CreateIdentity::AUDIT_ACTION_CREATED)
        // The operating-system account, encrypted, which is what a console actor
        // is until task T9 (decision 0016). Never an OTS account label here.
        ->and($entry->actor_label)->toBeString()
        ->and($entry->actor_label)->not->toBe('')
        ->and($entry->subject_type)->toBe(CreateIdentity::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $row->id)
        // An identity belongs to the platform and not to a practice. A
        // membership is a separate row with its own entry (task T2b).
        ->and($entry->tenant_id)->toBeNull()
        // Phase 2 has no authenticated actor until task T9, so a console run is
        // the operating-system account (decision 0016).
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->actor_type->value)->toBe('cli')
        // Null is the application encrypter's key, which until Phase 3 is
        // APP_KEY (decision 0016 section 2).
        ->and($entry->key_ref)->toBeNull()
        // No decision requires a reason for a creation; decision 0008's
        // requirement is tenant state changes.
        ->and($entry->reason)->toBeNull()
        // A console command comes from no address.
        ->and($entry->ip)->toBeNull()
        ->and($entry->context)->toBe([
            'account_type' => AccountType::Patient->value,
            'credential' => CreateIdentity::CREDENTIAL_NONE,
        ]);

    // Every column of the row, decrypted, scanned as one string. The encrypted
    // columns are read through the model's casts, so this sees what a reader
    // sees and not the ciphertext.
    $written = $entry->getAttributes();

    foreach (['actor_label', 'reason', 'context', 'ip'] as $encrypted) {
        $written[$encrypted] = $entry->{$encrypted};
    }

    $serialised = json_encode($written);

    expect($serialised)->not->toContain($address)
        ->and($serialised)->not->toContain('p2t2a-probe')
        ->and($serialised)->not->toContain('example.invalid');
});

it('writes no identity when the audit entry cannot be written', function (): void {
    // Rule 18 read as the contract states it: "an audited change that commits
    // without its audit entry is exactly what rule 18 forbids". The row and the
    // entry are one landlord transaction, so a failing entry takes the insert
    // with it.
    //
    // This is also the write_failed path, and the only way to reach it from a
    // file that may not run DDL and may not call DB::purge(): a real database
    // failure on the insert itself needs a schema change or a dropped
    // connection, and both would lose the transaction that undoes this test's
    // rows. What the substituted writer proves is the transaction and the
    // reporting; what it does not prove is a 1146 arriving from MySQL.
    $address = 'max@example.invalid';

    app()->instance(WritesAudit::class, new class implements WritesAudit
    {
        public function write(
            string $action,
            string $subjectType,
            ?string $subjectId = null,
            ?int $tenantId = null,
            ?string $reason = null,
            array $context = [],
        ): void {
            $pdo = new class extends PDOException
            {
                public function __construct()
                {
                    parent::__construct('SQLSTATE[HY000]: General error: 1146');

                    $this->code = 'HY000';
                    $this->errorInfo = ['HY000', 1146, "Table 'landlord_audit' doesn't exist"];
                }
            };

            throw new QueryException('landlord', 'insert into `landlord_audit` () values ()', [], $pdo);
        }
    });

    $this->artisan('ots:create-identity', ['type' => AccountType::PracticeUser->value])
        ->expectsQuestion('Email address', $address)
        ->expectsOutputToContain('could not be written')
        // The pair an operator diagnoses an outage with, and nothing else.
        ->expectsOutputToContain('SQLSTATE HY000')
        ->expectsOutputToContain('driver error 1146')
        ->doesntExpectOutputToContain($address)
        ->doesntExpectOutputToContain('insert into')
        ->doesntExpectOutputToContain("doesn't exist")
        ->assertExitCode(CreateIdentityCommand::FAILURE);

    expect(t2aRow($address))->toBeNull();
});

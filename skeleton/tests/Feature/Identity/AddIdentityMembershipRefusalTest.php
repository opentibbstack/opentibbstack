<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use OpenTibbStack\Core\Console\AddIdentityMembershipCommand;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\AddIdentityMembership;
use OpenTibbStack\Core\Identity\MembershipRefusal;
use OpenTibbStack\Core\Identity\MembershipRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\RollsBackLandlordRows;

/*
 * Every way adding a membership is refused, and what each one records
 * (Phase 2 deliverable 1, decisions 0004, 0007, 0016 and 0017, task T2b).
 *
 * Every duplicate here is a **real** one: a second row is offered to the real
 * unique index over (identity_id, tenant_id) and MySQL refuses it with error
 * 1062. Every missing identity is a **real** foreign-key failure, error 1452,
 * which is reachable without DDL because the identities foreign key is already
 * released. The writer has no "does it already exist" pre-check, so there is no
 * path that reports either without the database having refused one.
 *
 * ## Why the driver's message is the thing being kept out
 *
 * T12b's mask_bindings_in_exception_messages masks the bindings Laravel
 * substitutes, not the driver's own reason — QueryExceptionMaskingTest proves
 * exactly that. On this table the colliding values are record ids rather than an
 * address, but the exception still carries the statement and its connection
 * details, and the prompt path reaches this writer with an address in memory, so
 * the T2a rule holds unchanged: no QueryException is rendered, attached or
 * reported.
 *
 * Addresses are under reserved example domains, which can never route anywhere.
 *
 * Nothing here runs DDL or calls DB::purge(), which is what
 * {@see RollsBackLandlordRows} needs. MySQL does not roll back AUTO_INCREMENT,
 * which is why no test here asserts a literal id.
 */

uses(RollsBackLandlordRows::class);

/**
 * One landlord tenant row, with no database and no MySQL account behind it.
 */
function p2t2bRefusedTenantRow(string $subdomain, TenantState $state = TenantState::Active): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->insertGetId([
        'name' => 'Example Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_t_fake_'.$subdomain,
        'db_username' => 'ots_t_fake_'.$subdomain,
        'db_password' => 'not-a-real-credential',
        'state' => $state->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * One identity row, with no model and no normalisation.
 */
function p2t2bRefusedIdentityRow(string $email): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insertGetId([
        'email' => $email,
        'password' => null,
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * One membership row, with no model.
 */
function p2t2bRefusedMembershipRow(int $identityId, int $tenantId): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table(IdentityTenant::TABLE)->insertGetId([
        'identity_id' => $identityId,
        'tenant_id' => $tenantId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * How many memberships join this pair.
 */
function p2t2bRefusedMemberships(int $identityId, int $tenantId): int
{
    return DB::connection(LandlordMigrations::CONNECTION)
        ->table(IdentityTenant::TABLE)
        ->where('identity_id', $identityId)
        ->where('tenant_id', $tenantId)
        ->count();
}

/**
 * The audit entries this test wrote, in order.
 *
 * @return list<AuditEntry>
 */
function p2t2bRefusedEntries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

/**
 * Every column of one entry, decrypted through the model's casts, as one string.
 *
 * The encrypted columns are read through the accessors, so this sees what a
 * reader sees and not the ciphertext.
 */
function p2t2bRefusedSerialised(AuditEntry $entry): string
{
    $written = $entry->getAttributes();

    foreach (['actor_label', 'reason', 'context', 'ip'] as $encrypted) {
        $written[$encrypted] = $entry->{$encrypted};
    }

    return (string) json_encode($written);
}

/**
 * Collect every message the application logs while the callback runs.
 *
 * `report()` goes to the log through the exception handler, so this is what
 * proves it was not called.
 *
 * @return array{text: string, exceptions: list<Throwable>}
 */
function p2t2bRefusedLogged(Closure $run): array
{
    $text = [];
    $exceptions = [];

    Event::listen(static function (MessageLogged $logged) use (&$text, &$exceptions): void {
        $text[] = $logged->message;

        foreach ($logged->context as $value) {
            if ($value instanceof Throwable) {
                $exceptions[] = $value;

                for ($link = $value; $link !== null; $link = $link->getPrevious()) {
                    $text[] = $link->getMessage();
                }

                continue;
            }

            $text[] = is_scalar($value) ? (string) $value : json_encode($value);
        }
    });

    $run();

    return ['text' => implode("\n", $text), 'exceptions' => $exceptions];
}

it('really does get 1062 and 1452 from MySQL, which is why the error number decides', function (): void {
    // The control for everything below. MySQL reports both as SQLSTATE 23000, so
    // a caller that has to tell them apart cannot do it on the SQLSTATE.
    $identity = p2t2bRefusedIdentityRow('max@example.invalid');
    $tenant = p2t2bRefusedTenantRow('alpha');

    p2t2bRefusedMembershipRow($identity, $tenant);

    $duplicate = null;

    try {
        p2t2bRefusedMembershipRow($identity, $tenant);
    } catch (QueryException $exception) {
        $duplicate = $exception;
    }

    $missing = null;

    try {
        p2t2bRefusedMembershipRow(9_999_999, $tenant);
    } catch (QueryException $exception) {
        $missing = $exception;
    }

    // And one failure that is neither, which is what the write_failed case below
    // rides on: MySQL refuses a negative value for an UNSIGNED BIGINT on the
    // column itself, before any constraint is consulted.
    $outOfRange = null;

    try {
        p2t2bRefusedMembershipRow(-1, $tenant);
    } catch (QueryException $exception) {
        $outOfRange = $exception;
    }

    expect($outOfRange)->toBeInstanceOf(QueryException::class)
        ->and(DriverDiagnosis::errorNumber($outOfRange))->toBe(1264)
        ->and(DriverDiagnosis::errorNumber($outOfRange))->not->toBe(AddIdentityMembership::DUPLICATE_KEY)
        ->and(DriverDiagnosis::errorNumber($outOfRange))->not->toBe(AddIdentityMembership::FOREIGN_KEY_MISSING);

    expect($duplicate)->toBeInstanceOf(QueryException::class)
        ->and((string) $duplicate->getCode())->toBe('23000')
        ->and(DriverDiagnosis::errorNumber($duplicate))->toBe(AddIdentityMembership::DUPLICATE_KEY)
        ->and($missing)->toBeInstanceOf(QueryException::class)
        ->and((string) $missing->getCode())->toBe('23000')
        ->and(DriverDiagnosis::errorNumber($missing))->toBe(AddIdentityMembership::FOREIGN_KEY_MISSING);
});

it('reports a duplicate pair by the existing membership id', function (): void {
    $identity = p2t2bRefusedIdentityRow('max@example.invalid');
    $tenant = p2t2bRefusedTenantRow('alpha');
    $existing = p2t2bRefusedMembershipRow($identity, $tenant);

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha', 'identity' => (string) $identity])
        ->expectsOutputToContain('already belongs to tenant ['.$tenant.'], as membership ['.$existing.']')
        ->expectsOutputToContain('decision 0004')
        ->doesntExpectOutputToContain('Duplicate entry')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    // Still one row, and it is the one that was there first.
    expect(p2t2bRefusedMemberships($identity, $tenant))->toBe(1);
});

it('reports an identity that does not exist, from the foreign key', function (): void {
    // No pre-check: the foreign key decides. With the tenant row read and locked
    // inside the same transaction, a missing parent can only be the identity.
    $tenant = p2t2bRefusedTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha', 'identity' => '9999999'])
        ->expectsOutputToContain('There is no identity [9999999]')
        ->expectsOutputToContain('ots:create-identity')
        ->doesntExpectOutputToContain('foreign key')
        ->doesntExpectOutputToContain('CONSTRAINT')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table(IdentityTenant::TABLE)
        ->where('tenant_id', $tenant)->count())->toBe(0);
});

it('reports no identity for a prompted address without quoting it back', function (): void {
    $address = 'p2t2b-absent@example.invalid';

    p2t2bRefusedTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha'])
        ->expectsQuestion('Email address', $address)
        ->expectsOutputToContain('No identity holds that address')
        ->expectsOutputToContain('decision 0017')
        ->doesntExpectOutputToContain($address)
        ->doesntExpectOutputToContain('p2t2b-absent')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);
});

it('audits a success in one entry, carrying no address in any column', function (): void {
    // A local part nothing else in the row could hold. 'max' would also appear in
    // actor_label on a machine whose operating-system account is called that, so
    // the probe has to be distinctive rather than realistic.
    $address = 'p2t2b-audit@example.invalid';
    $identity = p2t2bRefusedIdentityRow($address);
    $tenant = p2t2bRefusedTenantRow('alpha');
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha'])
        ->expectsQuestion('Email address', $address)
        ->assertExitCode(AddIdentityMembershipCommand::SUCCESS);

    $entries = p2t2bRefusedEntries($baseline);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];
    $membership = IdentityTenant::query()
        ->where('identity_id', $identity)
        ->where('tenant_id', $tenant)
        ->firstOrFail();

    // All twelve columns AuditLog fills, so that "no address anywhere" is a
    // statement about the whole row and not about the ones a reader remembered.
    expect($entry->occurred_at)->not->toBeNull()
        ->and($entry->action)->toBe(AddIdentityMembership::AUDIT_ACTION_ADDED)
        // The operating-system account, encrypted, which is what a console actor
        // is until task T9 (decision 0016). Never an OTS account label here.
        ->and($entry->actor_label)->toBeString()
        ->and($entry->actor_label)->not->toBe('')
        ->and($entry->subject_type)->toBe(AddIdentityMembership::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $membership->id)
        // Unlike an identity, a membership *is* about one practice.
        ->and($entry->tenant_id)->toBe($tenant)
        // Phase 2 has no authenticated actor until task T9, so a console run is
        // the operating-system account (decision 0016).
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->actor_type->value)->toBe('cli')
        // Null is the application encrypter's key, which until Phase 3 is
        // APP_KEY (decision 0016 section 2).
        ->and($entry->key_ref)->toBeNull()
        // No decision requires a reason for adding a membership; decision 0008's
        // requirement is tenant state changes.
        ->and($entry->reason)->toBeNull()
        // A console command comes from no address.
        ->and($entry->ip)->toBeNull()
        ->and($entry->context)->toBe(['identity_id' => $identity]);

    $serialised = p2t2bRefusedSerialised($entry);

    expect($serialised)->not->toContain($address)
        ->and($serialised)->not->toContain('p2t2b-audit')
        ->and($serialised)->not->toContain('example.invalid');
});

it('audits every refusal slug with no subject and no address', function (
    string $case,
    string $slug,
): void {
    $address = 'p2t2b-slug@example.invalid';
    $identity = p2t2bRefusedIdentityRow($address);
    $tenant = p2t2bRefusedTenantRow('alpha');

    // The tenant_absent case needs a tenant that is already gone, and the
    // tenant_state case one that never permitted a membership, so both are
    // arranged before the baseline is taken.
    $stale = Tenant::query()->findOrFail($tenant);

    if ($case === 'duplicate_membership') {
        p2t2bRefusedMembershipRow($identity, $tenant);
    }

    if ($case === 'tenant_absent') {
        DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->where('id', $tenant)->delete();
    }

    if ($case === 'tenant_state') {
        DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->where('id', $tenant)
            ->update(['state' => TenantState::Exited->value]);
    }

    $baseline = $this->landlordAuditBaseline;
    $writer = app(AddIdentityMembership::class);

    $expectedIdentityId = $identity;

    $call = match ($case) {
        // A well-formed address that matches no identity: the one path where the
        // refusal carries no identity id, because there is none and the address
        // may not be recorded instead.
        'identity_absent_address' => function () use ($writer, $stale): void {
            $writer->addByAddress('p2t2b-nobody@example.invalid', $stale);
        },
        'identity_absent_id' => fn () => $writer->add(9_999_999, $stale),
        // An id MySQL refuses on the column itself rather than on a constraint,
        // which is the only driver failure on this table reachable without DDL
        // and with a working audit writer.
        'write_failed' => fn () => $writer->add(-1, $stale),
        default => fn () => $writer->add($identity, $stale),
    };

    if ($case === 'identity_absent_address') {
        $expectedIdentityId = null;
    }

    if ($case === 'identity_absent_id') {
        $expectedIdentityId = 9_999_999;
    }

    if ($case === 'write_failed') {
        $expectedIdentityId = -1;
    }

    $caught = null;

    try {
        $call();
    } catch (MembershipRefused $refusal) {
        $caught = $refusal;
    }

    expect($caught)->toBeInstanceOf(MembershipRefused::class)
        ->and($caught->refusal->value)->toBe($slug);

    $entries = p2t2bRefusedEntries($baseline);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->occurred_at)->not->toBeNull()
        ->and($entry->action)->toBe(AddIdentityMembership::AUDIT_ACTION_REFUSED)
        ->and($entry->actor_type->value)->toBe('cli')
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->actor_label)->toBeString()
        ->and($entry->actor_label)->not->toBe('')
        ->and($entry->subject_type)->toBe(AddIdentityMembership::AUDIT_SUBJECT)
        // Nothing was written, so there is no record to point at.
        ->and($entry->subject_id)->toBeNull()
        ->and($entry->tenant_id)->toBe($tenant)
        ->and($entry->reason)->toBeNull()
        ->and($entry->ip)->toBeNull()
        ->and($entry->key_ref)->toBeNull()
        ->and($entry->context)->toBe([
            'identity_id' => $expectedIdentityId,
            'refusal' => $slug,
        ]);

    $serialised = p2t2bRefusedSerialised($entry);

    expect($serialised)->not->toContain($address)
        ->and($serialised)->not->toContain('p2t2b-slug')
        ->and($serialised)->not->toContain('p2t2b-nobody')
        ->and($serialised)->not->toContain('example.invalid');
})->with([
    ['duplicate_membership', MembershipRefusal::DuplicateMembership->value],
    ['identity_absent_id', MembershipRefusal::IdentityAbsent->value],
    ['identity_absent_address', MembershipRefusal::IdentityAbsent->value],
    ['tenant_absent', MembershipRefusal::TenantAbsent->value],
    ['tenant_state', MembershipRefusal::TenantState->value],
    ['write_failed', MembershipRefusal::WriteFailed->value],
]);

it('lets no address reach a log line, an exception message or report()', function (): void {
    $address = 'p2t2b-log@example.invalid';
    $identity = p2t2bRefusedIdentityRow($address);
    $tenant = p2t2bRefusedTenantRow('alpha');

    p2t2bRefusedMembershipRow($identity, $tenant);

    $logged = p2t2bRefusedLogged(function () use ($address): void {
        $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha'])
            ->expectsQuestion('Email address', $address)
            ->assertExitCode(AddIdentityMembershipCommand::FAILURE);
    });

    expect($logged['text'])->not->toContain($address)
        ->and($logged['text'])->not->toContain('p2t2b-log')
        ->and($logged['text'])->not->toContain('Duplicate entry');

    // report() is never called on a QueryException from this table, the same
    // departure from ChangeTenantState that CreateIdentity makes.
    foreach ($logged['exceptions'] as $reported) {
        expect($reported)->not->toBeInstanceOf(QueryException::class);
    }
});

it('writes no membership when the audit entry cannot be written', function (): void {
    // Rule 18 read as the contract states it: "an audited change that commits
    // without its audit entry is exactly what rule 18 forbids". The row and the
    // entry are one landlord transaction, so a failing entry takes the insert
    // with it.
    //
    // What the substituted writer proves is the transaction and the reporting;
    // what it does not prove is a 1146 arriving from MySQL, which would need a
    // schema change and would lose the transaction that undoes this test's rows.
    $identity = p2t2bRefusedIdentityRow('max@example.invalid');
    $tenant = p2t2bRefusedTenantRow('alpha');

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

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha', 'identity' => (string) $identity])
        ->expectsOutputToContain('could not be written')
        // The pair an operator diagnoses an outage with, and nothing else.
        ->expectsOutputToContain('SQLSTATE HY000')
        ->expectsOutputToContain('driver error 1146')
        ->doesntExpectOutputToContain('insert into')
        ->doesntExpectOutputToContain("doesn't exist")
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    expect(p2t2bRefusedMemberships($identity, $tenant))->toBe(0);
});

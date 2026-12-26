<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Audit\ActingIdentity;
use OpenTibbStack\Core\Audit\ActorResolver;
use OpenTibbStack\Core\Audit\AuditLog;
use OpenTibbStack\Core\Audit\MissingTable;
use OpenTibbStack\Core\Audit\OsUser;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RollsBackLandlordRows;

/*
 * The one database failure an audit write may tolerate (task T-A2).
 *
 * `ots:migrate-landlord` may be the very run that creates the audit table, so
 * it tolerates "that table does not exist" and warns. Everything else must
 * reach the caller: an audited change that happened with nothing recording it
 * is what AGENTS.md rule 18 forbids.
 *
 * Both directions are provoked from a real database, by pointing one write at a
 * table that is not there and another at a table whose columns do not match.
 * MissingTableTest covers the SQLSTATE and driver-code pairs MySQL will not
 * produce on demand.
 */

uses(RollsBackLandlordRows::class);

/**
 * An audit log whose entries are aimed at a given table.
 *
 * The entry factory is the audit log's only seam, and this is what it is for.
 * It cannot weaken anything: the append-only refusals live on the model and in
 * the statement policy, not here.
 */
function auditLogWriting(string $table): AuditLog
{
    return new AuditLog(
        // A console actor and no signed-in account, which is what this file is
        // about: the tolerant write belongs to `ots:migrate-landlord`. The
        // pinned identity is empty and the signed-in lookup answers nobody, so
        // the resolver takes its console branch (task T14).
        new ActorResolver(
            OsUser::forThisMachine(),
            static fn (): bool => true,
            new ActingIdentity,
            static fn (): ?int => null,
        ),
        static fn (): ?string => null,
        static fn (): AuditEntry => (new AuditEntry)->setTable($table),
    );
}

it('writes normally when the table is there', function (): void {
    // One entry since the test began: the harness's own migrate run audited
    // itself, and an audit entry cannot be removed afterwards.
    expect(auditLogWriting(AuditEntry::TABLE)->writeTolerantly('landlord.migrated', 'landlord-database'))
        ->toBeTrue()
        ->and(AuditEntry::query()->where('id', '>', $this->landlordAuditBaseline)->count())->toBe(1);
});

it('reports a missing table rather than throwing', function (): void {
    expect(auditLogWriting('landlord_audit_not_here')->writeTolerantly('landlord.migrated', 'landlord-database'))
        ->toBeFalse();
});

it('throws for a missing table on an ordinary write', function (): void {
    // Only the tolerant write tolerates it. Every other caller fails.
    expect(fn () => auditLogWriting('landlord_audit_not_here')->write('landlord.migrated', 'landlord-database'))
        ->toThrow(QueryException::class);
});

it('is a missing table that MySQL reports as 1146', function (): void {
    // Proves the pair the tolerant write looks for is the pair a real MySQL
    // server sends, rather than one this code invented.
    try {
        auditLogWriting('landlord_audit_not_here')->write('landlord.migrated', 'landlord-database');
    } catch (QueryException $exception) {
        expect((string) $exception->getCode())->toBe(MissingTable::SQLSTATE)
            ->and($exception->errorInfo[1] ?? null)->toBe(MissingTable::MYSQL_ERROR)
            ->and(MissingTable::caused($exception))->toBeTrue();

        return;
    }

    expect(false)->toBeTrue();
});

it('lets every other database failure through', function (): void {
    // The `migrations` table exists and has none of these columns, so MySQL
    // refuses the statement for a reason that is not a missing table.
    $call = fn () => auditLogWriting('migrations')->writeTolerantly('landlord.migrated', 'landlord-database');

    expect($call)->toThrow(QueryException::class);

    try {
        $call();
    } catch (QueryException $exception) {
        expect(MissingTable::caused($exception))->toBeFalse()
            ->and((string) $exception->getCode())->not->toBe(MissingTable::SQLSTATE);
    }
});

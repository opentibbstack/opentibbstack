<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * The shape of the landlord audit table (Phase 1 task T-A2).
 *
 * The assertions here are about the schema, not the model: a constraint the
 * database enforces holds for a hand-written row, a seeder and a future
 * procedural page, and a constraint only the model enforces does not.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * @return array<string, string>
 */
function auditColumnTypes(): array
{
    return array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(AuditEntry::TABLE),
        'type_name',
        'name',
    );
}

/**
 * @return array<string, bool>
 */
function auditNullability(): array
{
    /** @var array<string, bool> $nullable */
    $nullable = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(AuditEntry::TABLE),
        'nullable',
        'name',
    );

    return $nullable;
}

it('creates the audit table on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable(AuditEntry::TABLE))->toBeTrue();
});

it('builds every column an entry needs, and no others', function (): void {
    expect(auditColumnTypes())->toBe([
        'id' => 'bigint',
        'occurred_at' => 'datetime',
        'action' => 'varchar',
        'actor_type' => 'varchar',
        'actor_id' => 'bigint',
        'actor_label' => 'text',
        'tenant_id' => 'bigint',
        'subject_type' => 'varchar',
        'subject_id' => 'varchar',
        'reason' => 'text',
        'context' => 'text',
        'ip' => 'text',
        'key_ref' => 'varchar',
    ]);
});

it('records the time to the microsecond', function (): void {
    // Two entries written in the same second still have an order. The model's
    // date format has to match this, or the fractional part is dropped on the
    // way in.
    $column = collect(Schema::connection(LandlordMigrations::CONNECTION)->getColumns(AuditEntry::TABLE))
        ->firstWhere('name', 'occurred_at');

    expect($column)->not->toBeNull()
        ->and($column['type'])->toBe('datetime(6)');
});

it('requires an actor label and allows a missing IP address', function (): void {
    // An entry whose actor is unknown stores the word `unknown`, not nothing:
    // an empty actor label reads as an entry nobody wrote. An IP address is
    // genuinely absent for a console or scheduled action, and a placeholder
    // there would be a value that looks like an address and is not.
    $nullable = auditNullability();

    expect($nullable['actor_label'])->toBeFalse()
        ->and($nullable['ip'])->toBeTrue();
});

it('requires a value in exactly the columns an entry cannot be read without', function (): void {
    $nullable = array_keys(array_filter(auditNullability()));

    expect($nullable)->toBe(['actor_id', 'tenant_id', 'subject_id', 'reason', 'ip', 'key_ref']);
});

it('carries a nullable, unindexed key reference', function (): void {
    // Decision 0016: null is the application key; Phase 3 writes new rows under
    // the platform key and keeps APP_KEY as a read key. It is read per row
    // while decrypting that row and never searched, so it gets no index.
    $nullable = auditNullability();

    $indexed = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(AuditEntry::TABLE))
        ->pluck('columns')
        ->flatten()
        ->all();

    expect($nullable)->toHaveKey('key_ref')
        ->and($nullable['key_ref'])->toBeTrue()
        ->and($indexed)->not->toContain('key_ref');
});

it('indexes what an audit query asks for, and nothing that reveals a name', function (): void {
    // AGENTS.md rule 13: no index that reveals plaintext or a name prefix. The
    // encrypted columns are therefore unindexed, now and later.
    $indexes = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(AuditEntry::TABLE))
        ->mapWithKeys(static fn (array $index): array => [implode(',', $index['columns']) => $index]);

    expect($indexes->keys()->sort()->values()->all())
        ->toBe(['action', 'actor_id', 'id', 'occurred_at', 'tenant_id']);

    foreach (['occurred_at', 'action', 'actor_id', 'tenant_id'] as $column) {
        expect($indexes[$column]['unique'])->toBeFalse()
            ->and($indexes[$column]['primary'])->toBeFalse();
    }
});

it('has no foreign keys, so an entry outlives its subject', function (): void {
    // A tenant may be deleted one day, after export and a grace period
    // (decision 0008). A cascade would delete the history of that deletion and
    // a restrict would block it.
    expect(Schema::connection(LandlordMigrations::CONNECTION)->getForeignKeys(AuditEntry::TABLE))->toBe([]);
});

it('has no created_at or updated_at', function (): void {
    // occurred_at is the one time an entry has. updated_at would describe
    // something that cannot happen to an append-only row.
    expect(auditColumnTypes())->not->toHaveKey('created_at')
        ->and(auditColumnTypes())->not->toHaveKey('updated_at');
});

it('has no hash-chain columns yet, on purpose', function (): void {
    // Decision 0007 requires a hash chain. Chaining needs the framework
    // encryption service, which is Phase 3 deliverable 2, so Phase 4 adds the
    // columns and a genesis row in its own migration and verification covers
    // rows from the genesis forward. This test records the gap: whoever adds
    // the columns changes it.
    expect(auditColumnTypes())->not->toHaveKey('hash')
        ->and(auditColumnTypes())->not->toHaveKey('previous_hash');
});

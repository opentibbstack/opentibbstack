<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\HandoffCode;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\MigratesLandlordOnce;

/*
 * The shape of the handoff token table (Phase 2 deliverable 3, decision 0024
 * section 1, task T10).
 *
 * These tests read the schema and write nothing, which is what
 * {@see MigratesLandlordOnce} is for: the landlord schema is built once for the
 * whole process and these add nothing to the bill.
 */

uses(MigratesLandlordOnce::class);

it('creates the identity_handoff_token table on the landlord connection', function (): void {
    // Landlord and not tenant, and it could not be anything else: the row names
    // an identity and a tenant, both landlord rows, and it has to be readable
    // from a practice host where the tenant's own MySQL account cannot see the
    // landlord database at all (decision 0003).
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable(HandoffToken::TABLE))->toBeTrue();
});

it('builds every column a token needs, and no others', function (): void {
    // The absences are the point as much as the presences. There is no key_ref,
    // because nothing here goes through Casts\EncryptedText and so there is
    // nothing for Phase 3 deliverable 11 to re-wrap; no ip or user agent, which
    // would be personal data on a table that is deleted rather than audited; no
    // attempt counter, which is task T18's; and no practice name, ever
    // (decision 0015).
    $types = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(HandoffToken::TABLE),
        'type_name',
        'name',
    );

    expect($types)->toBe([
        'id' => 'bigint',
        'identity_id' => 'bigint',
        'tenant_id' => 'bigint',
        // char and not varchar: every selector is exactly this many characters.
        'selector' => 'char',
        // The same width and kind of value as identities.password.
        'token_hash' => 'varchar',
        // char for the same reason as selector.
        'browser_handle' => 'char',
        'credential_version' => 'bigint',
        'factor_at' => 'timestamp',
        // The absolute deadline's origin (task T17): when the central sign-in
        // this token comes from happened. Added by its own migration, after
        // factor_at, so the three values a token carries across hosts sit
        // together.
        'session_started_at' => 'timestamp',
        'factor_method' => 'varchar',
        'expires_at' => 'timestamp',
        'used_at' => 'timestamp',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ]);
});

it('sizes the two fixed-width columns to what the generator produces', function (): void {
    // So that a change to the token's shape cannot leave a column that silently
    // truncates. MySQL pads a CHAR on read, and a selector one character short of
    // its column would match the wrong row or no row at all.
    $lengths = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(HandoffToken::TABLE),
        'type',
        'name',
    );

    expect($lengths['selector'])->toBe('char('.HandoffCode::SELECTOR_LENGTH.')')
        ->and($lengths['browser_handle'])->toBe('char('.HandoffCode::HANDLE_LENGTH.')');
});

it('indexes the selector uniquely, the two links once each, and nothing else', function (): void {
    // AGENTS.md rule 13 forbids an index that reveals a stored value: there is
    // none on token_hash, now or later, and none on browser_handle. None on
    // used_at or expires_at either — a handful of rows per identity give no
    // selectivity, and the cleanup DELETE is keyed by identity_id.
    //
    // The selector is unique **platform-wide**, unlike identity_recovery_code's
    // composite: a recovery code is looked up by identity because the pending
    // session already names one, while a handoff token is the thing that names
    // the identity.
    $indexes = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(HandoffToken::TABLE))
        ->mapWithKeys(static fn (array $index): array => [implode(',', $index['columns']) => $index]);

    expect($indexes->keys()->sort()->values()->all())->toBe(['id', 'identity_id', 'selector', 'tenant_id'])
        ->and($indexes['selector']['unique'])->toBeTrue()
        ->and($indexes['selector']['primary'])->toBeFalse()
        ->and($indexes['identity_id']['unique'])->toBeFalse()
        ->and($indexes['tenant_id']['unique'])->toBeFalse();
});

it('restricts both foreign keys on update and on delete', function (): void {
    // Task T10 does ship a delete path — HandoffTokens sweeps an identity's spent
    // and expired rows on every issue — and it deletes those rows itself, inside
    // the transaction. A test that deletes an identity or a tenant with a live
    // token is still refused by the database, which is the point: a cascade must
    // not quietly remove a credential.
    $keys = collect(Schema::connection(LandlordMigrations::CONNECTION)->getForeignKeys(HandoffToken::TABLE))
        ->mapWithKeys(static fn (array $key): array => [implode(',', $key['columns']) => $key]);

    expect($keys->keys()->sort()->values()->all())->toBe(['identity_id', 'tenant_id'])
        ->and($keys['identity_id']['foreign_table'])->toBe(Identity::TABLE)
        ->and($keys['identity_id']['foreign_columns'])->toBe(['id'])
        ->and($keys['identity_id']['on_update'])->toBe('restrict')
        ->and($keys['identity_id']['on_delete'])->toBe('restrict')
        ->and($keys['tenant_id']['foreign_table'])->toBe('tenants')
        ->and($keys['tenant_id']['foreign_columns'])->toBe(['id'])
        ->and($keys['tenant_id']['on_update'])->toBe('restrict')
        ->and($keys['tenant_id']['on_delete'])->toBe('restrict');
});

it('makes every column a row starts without nullable, and the rest not', function (): void {
    $nullable = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(HandoffToken::TABLE),
        'nullable',
        'name',
    );

    // `used_at` is nullable because null is what unspent means, and it is what
    // the conditional UPDATE tests. `factor_at` and `factor_method` are nullable
    // because an account can in principle hold a session with no recorded pass
    // and an insert must not fail over it. Everything else is NOT NULL: a token
    // with no verifier, no handle, no expiry or no recorded credential version is
    // a token nothing could ever refuse correctly.
    expect($nullable)->toBe([
        'id' => false,
        'identity_id' => false,
        'tenant_id' => false,
        'selector' => false,
        'token_hash' => false,
        'browser_handle' => false,
        'credential_version' => false,
        'factor_at' => true,
        // Nullable only for rows written before the column existed, which the
        // exchange refuses before spending them. `HandoffTokens::issue()` will
        // not mint a token without the value, so nothing this release writes
        // holds null.
        'session_started_at' => true,
        'factor_method' => true,
        'expires_at' => false,
        'used_at' => true,
        'created_at' => true,
        'updated_at' => true,
    ]);
});

it('hides the two columns that must never reach an array or a log', function (): void {
    // The hash is a credential and the handle is a secret while the row is live.
    // `selector` is deliberately not hidden: it is a handle that is not worth
    // protecting, and an operator query has to be able to name a row by something
    // other than its id.
    $hidden = (new HandoffToken)->getHidden();

    sort($hidden);

    expect($hidden)->toBe(['browser_handle', 'token_hash']);
});

it('mass assigns nothing', function (): void {
    // Including a column a later migration adds (AGENTS.md rule 17). Every write
    // goes through the connection's query builder in HandoffTokens.
    expect((new HandoffToken)->getGuarded())->toBe(['*']);
});

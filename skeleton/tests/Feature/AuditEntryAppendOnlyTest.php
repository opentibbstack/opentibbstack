<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Exceptions\AuditIsAppendOnly;
use OpenTibbStack\Core\Exceptions\StatementRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RollsBackLandlordRows;

/*
 * The audit log is append-only (AGENTS.md rule 20, task T-A2).
 *
 * Every route Eloquent offers to an update or a delete is tried here, including
 * the quiet variants that exist precisely to skip the model events, and the two
 * protected methods where an update or a delete actually reaches the database.
 * Anything that goes round the model instead — a query builder, a procedural
 * page, a hand-written statement — meets the statement policy, which is the
 * second half of this file.
 *
 * Each test ends by checking the row is still exactly as it was. A refusal that
 * throws after writing is not a refusal.
 */

uses(RollsBackLandlordRows::class);

/**
 * How many entries have been written since the test began.
 *
 * The harness rebuilds the schema by running ots:migrate-landlord, which audits
 * itself, so there is always one entry in the table before a test starts and no
 * way to remove it (see RollsBackLandlordRows::$landlordAuditBaseline).
 */
function entriesAfter(int $baseline): int
{
    return AuditEntry::query()->where('id', '>', $baseline)->count();
}

/**
 * One written entry, read back as a model.
 */
function writtenEntry(): AuditEntry
{
    app(WritesAudit::class)->write(
        action: 'tenant.created',
        subjectType: 'tenant',
        subjectId: '1',
        tenantId: 1,
        reason: 'the practice signed up',
        context: ['subdomain' => 'demo'],
    );

    $entry = AuditEntry::query()->orderByDesc('id')->firstOrFail();

    expect($entry->exists)->toBeTrue();

    return $entry;
}

/**
 * The row exactly as the database holds it, casts not involved.
 *
 * @return array<string, mixed>
 */
function rawEntryRow(int $id): array
{
    $row = DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->where('id', $id)
        ->first();

    return (array) $row;
}

it('writes an entry', function (): void {
    // The baseline the rest of this file attacks. An INSERT is the one write a
    // protected table accepts.
    expect(writtenEntry()->getKey())->toBeInt()
        ->and(entriesAfter($this->landlordAuditBaseline))->toBe(1);
});

it('refuses every model route to a change', function (string $method): void {
    $entry = writtenEntry();
    $before = rawEntryRow((int) $entry->getKey());

    $call = match ($method) {
        'save' => function () use ($entry): void {
            $entry->forceFill(['action' => 'tenant.tampered']);
            $entry->save();
        },
        'saveQuietly' => function () use ($entry): void {
            $entry->forceFill(['action' => 'tenant.tampered']);
            $entry->saveQuietly();
        },
        'update' => fn () => $entry->update(['action' => 'tenant.tampered']),
        'updateQuietly' => fn () => $entry->updateQuietly(['action' => 'tenant.tampered']),
        'updateOrFail' => fn () => $entry->updateOrFail(['action' => 'tenant.tampered']),
        'push' => function () use ($entry): void {
            $entry->forceFill(['action' => 'tenant.tampered']);
            $entry->push();
        },
        'pushQuietly' => function () use ($entry): void {
            $entry->forceFill(['action' => 'tenant.tampered']);
            $entry->pushQuietly();
        },
        'delete' => fn () => $entry->delete(),
        'deleteQuietly' => fn () => $entry->deleteQuietly(),
        'deleteOrFail' => fn () => $entry->deleteOrFail(),
        'forceDelete' => fn () => $entry->forceDelete(),
        'destroy' => fn () => AuditEntry::destroy($entry->getKey()),
    };

    expect($call)->toThrow(AuditIsAppendOnly::class);

    expect(rawEntryRow((int) $entry->getKey()))->toBe($before)
        ->and(entriesAfter($this->landlordAuditBaseline))->toBe(1);
})->with([
    'save',
    'saveQuietly',
    'update',
    'updateQuietly',
    'updateOrFail',
    'push',
    'pushQuietly',
    'delete',
    'deleteQuietly',
    'deleteOrFail',
    'forceDelete',
    'destroy',
]);

it('refuses a change even when the attributes are untouched', function (): void {
    // Eloquent skips an UPDATE for a model that is not dirty, so a save on a
    // clean model would otherwise look like a permitted no-op and leave the
    // refusal untested for the route that matters most.
    $entry = writtenEntry();

    expect(fn () => $entry->save())->toThrow(AuditIsAppendOnly::class);
});

it('names the entry and the method it refused, and no column value', function (): void {
    // This exception is reported and logged. The reason, the context, the actor
    // label and the IP address are encrypted precisely so they stay out of
    // both (AGENTS.md rule 11).
    $entry = writtenEntry();

    try {
        $entry->delete();
    } catch (AuditIsAppendOnly $exception) {
        expect($exception->getMessage())->toContain('delete')
            ->and($exception->getMessage())->toContain('['.$entry->getKey().']')
            ->and($exception->getMessage())->not->toContain('the practice signed up')
            ->and($exception->getMessage())->not->toContain('demo');

        return;
    }

    expect(false)->toBeTrue();
});

it('refuses a change that goes round the model', function (string $route): void {
    // The statement policy, not the model: a query builder never touches the
    // model, so this is the wall that stops a procedural page or a seeder.
    $entry = writtenEntry();
    $before = rawEntryRow((int) $entry->getKey());

    $table = fn () => DB::connection(LandlordMigrations::CONNECTION)->table(AuditEntry::TABLE);

    $call = match ($route) {
        'eloquent update' => fn () => AuditEntry::query()->where('id', $entry->getKey())
            ->update(['action' => 'tenant.tampered']),
        'eloquent delete' => fn () => AuditEntry::query()->where('id', $entry->getKey())->delete(),
        'builder update' => fn () => $table()->where('id', $entry->getKey())
            ->update(['action' => 'tenant.tampered']),
        'builder delete' => fn () => $table()->where('id', $entry->getKey())->delete(),
        'builder truncate' => fn () => $table()->truncate(),
        'builder upsert' => fn () => $table()->upsert(
            [['id' => $entry->getKey(), 'action' => 'tenant.tampered']],
            ['id'],
            ['action'],
        ),
        'locking read' => fn () => $table()->where('id', $entry->getKey())->lockForUpdate()->get(),
    };

    expect($call)->toThrow(StatementRefused::class);

    expect(rawEntryRow((int) $entry->getKey()))->toBe($before)
        ->and(entriesAfter($this->landlordAuditBaseline))->toBe(1);
})->with([
    'eloquent update',
    'eloquent delete',
    'builder update',
    'builder delete',
    'builder truncate',
    'builder upsert',
    'locking read',
]);

it('still allows a plain read', function (): void {
    // Protection is not a lock: the audit viewer, the exit archive and the
    // platform admin screens all have to read this table.
    $entry = writtenEntry();

    // After this test's own baseline: `tenant.created` is what every real tenant
    // creation audits, and since task P2-T0d those files no longer drop the table
    // between tests, so entries from an earlier file are still here.
    expect(AuditEntry::query()
        ->where('id', '>', $this->landlordAuditBaseline)
        ->where('action', 'tenant.created')
        ->count())->toBe(1)
        ->and(AuditEntry::query()->find($entry->getKey()))->not->toBeNull();
});

it('allows a replica of an entry to be written as a new entry', function (): void {
    // replicate() hands back an unsaved copy, and inserting it is an INSERT
    // like any other. The copy must not overwrite the original.
    $entry = writtenEntry();

    $copy = $entry->replicate();
    $copy->save();

    expect($copy->getKey())->not->toBe($entry->getKey())
        ->and(entriesAfter($this->landlordAuditBaseline))->toBe(2);
});

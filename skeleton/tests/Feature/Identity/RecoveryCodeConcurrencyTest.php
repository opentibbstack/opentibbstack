<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\CleansLandlordRows;
use Tests\Support\RecoveryFixtures;
use Tests\Support\TotpFixtures;

/*
 * Two creations cannot leave two sets (Phase 2 deliverable 5, decision 0023
 * section 6, task T14).
 *
 * ## What a test can and cannot prove here
 *
 * Pest runs one process against one connection, so two genuinely simultaneous
 * HTTP requests cannot be issued, and nothing in this file pretends otherwise.
 * What is proved instead, in four parts:
 *
 *  1. the identity row really is locked, and locked **first**, before any
 *     statement touches the code table;
 *  2. a second database session asking for the same row while that transaction is
 *     open is **refused by MySQL**, which is what makes the lock more than a
 *     clause in a statement log;
 *  3. the invariant holds under interleaving: whatever order two creations land
 *     in, exactly ten rows exist;
 *  4. single use is decided by the database, by an affected-row count, which is
 *     the real arbiter whether or not two processes are involved.
 *
 * ## Why this file is on CleansLandlordRows
 *
 * A second connection cannot see rows held inside another connection's open
 * transaction, so {@see RollsBackLandlordRows} would hide the identity row from
 * the probe below. These tests therefore commit their rows and the trait deletes
 * them afterwards — which is why task T14 added the three factor tables to that
 * trait's delete list.
 */

uses(CleansLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class);

afterEach(function (): void {
    // The probe holds its own PDO; dropping it keeps one connection per test
    // rather than one per test that ever ran.
    $this->forgetProbeConnection();
});

it('locks the identity row before it touches the code table', function (): void {
    [$identity] = $this->totpEnrolled();

    $statements = [];

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        function (object $query) use (&$statements): void {
            if (is_string($query->sql)) {
                $statements[] = strtolower($query->sql);
            }
        },
    );

    $this->recoveryCreate();

    $lock = null;
    $firstCodeStatement = null;

    foreach ($statements as $index => $sql) {
        if ($lock === null && str_contains($sql, Identity::TABLE) && str_contains($sql, 'for update')) {
            $lock = $index;
        }

        if ($firstCodeStatement === null && str_contains($sql, RecoveryCodeFactor::TABLE)) {
            $firstCodeStatement = $index;
        }
    }

    // The lock is taken, and it is taken first: one lock order across the whole
    // identity path, so two of these transactions cannot deadlock against each
    // other (decision 0023 section 6).
    expect($lock)->not->toBeNull()
        ->and($firstCodeStatement)->not->toBeNull()
        ->and($lock)->toBeLessThan($firstCodeStatement)
        ->and((int) $identity->id)->toBeGreaterThan(0);
});

it('blocks a second session that asks for the same identity row', function (): void {
    [$identity] = $this->totpEnrolled();

    $landlord = DB::connection(LandlordMigrations::CONNECTION);

    $probe = $this->probeConnection();

    // One second, so a blocked read fails quickly instead of hanging the suite.
    // A constant statement with nothing interpolated into it: there is no way to
    // set a session variable through the query builder, and AGENTS.md rule 21 is
    // about SQL built by concatenation, which this is not.
    $probe->statement('SET SESSION innodb_lock_wait_timeout = 1');

    // The control first: with nothing holding the row, the probe reads it.
    expect($probe->table(Identity::TABLE)->where('id', $identity->id)->lockForUpdate()->value('id'))
        ->not->toBeNull();

    $landlord->beginTransaction();

    try {
        $landlord->table(Identity::TABLE)->where('id', $identity->id)->lockForUpdate()->value('id');

        $blocked = false;

        try {
            $probe->table(Identity::TABLE)->where('id', $identity->id)->lockForUpdate()->value('id');
        } catch (QueryException) {
            // Lock wait timeout: the row really is held, which is what makes the
            // ordering above worth asserting.
            $blocked = true;
        }

        expect($blocked)->toBeTrue();
    } finally {
        $landlord->rollBack();
    }

    // And once it is released, the probe reads it again.
    expect($probe->table(Identity::TABLE)->where('id', $identity->id)->lockForUpdate()->value('id'))
        ->not->toBeNull();
});

it('leaves exactly ten rows however two creations interleave', function (): void {
    [$identity] = $this->totpEnrolled();

    $first = $this->recoveryCreate();
    $second = $this->recoveryCreate();

    expect($this->recoveryCodeRows((int) $identity->id))->toHaveCount(RecoveryCode::SET_SIZE)
        ->and($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE)
        // None of the first set survives: the delete and the insert are one
        // transaction, so there is no window in which twenty rows exist.
        ->and(array_intersect($first, $second))->toBe([]);

    $selectors = array_map(
        static fn (object $row): string => is_string($row->selector) ? $row->selector : '',
        $this->recoveryCodeRows((int) $identity->id),
    );

    foreach ($first as $code) {
        expect($selectors)->not->toContain($this->selectorOf($code));
    }
});

it('lets the database decide single use, by affected rows', function (): void {
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    $row = $this->recoveryCodeRows((int) $identity->id)[0];

    $spend = fn (): int => DB::connection(LandlordMigrations::CONNECTION)
        ->table(RecoveryCodeFactor::TABLE)
        // @phpstan-ignore-next-line property.nonObject (a stdClass row)
        ->where('id', $row->id)
        ->whereNull('used_at')
        ->update(['used_at' => now()->toDateTimeString()]);

    // The same statement the service runs, twice. The second affects nothing,
    // which is what makes a code single use whether or not two processes are
    // racing: a SELECT and then an UPDATE would let both pass.
    expect($spend())->toBe(1)
        ->and($spend())->toBe(0);
});

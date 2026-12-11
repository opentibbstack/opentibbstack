<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Tenancy\OrphanReport;
use OpenTibbStack\Core\Tenancy\TenantNames;
use OpenTibbStack\Core\Tenancy\TenantStatusReport;
use OpenTibbStack\Core\Tenancy\TenantStatusRow;

/*
 * What `ots:tenant-status` says about a tenant (Phase 1 task T12).
 *
 * No database and no application: the classifier holds no connection and runs no
 * query, which is what makes every schema word and every privacy rule testable
 * without MySQL. `skeleton/tests/Feature/TenantStatusCommandTest.php` is the
 * wiring and the refusals, and `TenantStatusRealTest.php` is the same classifier
 * against real tenant databases.
 */

/**
 * One tenant row, as the list query hands it over.
 *
 * @return array{id: int, subdomain: string, database: string, db_username: string, state: string}
 */
function t12Row(int $id, string $subdomain = 'one', TenantState $state = TenantState::Active): array
{
    return [
        'id' => $id,
        'subdomain' => $subdomain,
        'database' => 'ots_t_'.$id,
        'db_username' => 'ots_t_'.$id,
        'state' => $state->value,
    ];
}

/**
 * An orphan report over the same rows, with a healthy server behind it.
 *
 * @param  list<array{id: int, subdomain: string, database: string, db_username: string, state: string}>  $rows
 */
function t12Healthy(array $rows): OrphanReport
{
    $schemas = [];
    $tables = [];
    $accounts = [];

    foreach ($rows as $row) {
        $schemas[] = $row['database'];
        $tables[$row['database']] = ['migrations'];
        $accounts[$row['db_username']] = 1;
    }

    return OrphanReport::from(
        TenantNames::forEnvironment('production', null),
        $rows,
        $schemas,
        $tables,
        $accounts,
        'migrations',
        static fn (int $id): string => OrphanReport::EVIDENCE_NONE,
    );
}

it('calls a tenant with nothing pending current', function (): void {
    $rows = [t12Row(1)];

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 3, 'pending' => 0, 'repository' => true]],
        t12Healthy($rows),
        true,
    );

    expect($report->rows[0]->schema)->toBe(TenantStatusRow::SCHEMA_CURRENT)
        ->and($report->rows[0]->displaySchema())->toBe('current')
        ->and($report->needsAttention())->toBeFalse()
        ->and($report->schemaCounts())->toBe(['current' => 1]);
});

it('says how many migrations a tenant is behind', function (): void {
    $rows = [t12Row(1)];

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 1, 'pending' => 2, 'repository' => true]],
        t12Healthy($rows),
        true,
    );

    expect($report->rows[0]->schema)->toBe(TenantStatusRow::SCHEMA_BEHIND)
        ->and($report->rows[0]->pending)->toBe(2)
        ->and($report->rows[0]->displaySchema())->toBe('behind (2)')
        ->and($report->needsAttention())->toBeTrue();
});

it('tells a database with no migration repository from one that is behind', function (): void {
    $rows = [t12Row(1)];

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 0, 'pending' => 2, 'repository' => false]],
        t12Healthy($rows),
        true,
    );

    // Not "behind 2": nothing in that database records what schema it is on, so
    // the count is not a fact about it.
    expect($report->rows[0]->schema)->toBe(TenantStatusRow::SCHEMA_NOT_MIGRATED)
        ->and($report->rows[0]->pending)->toBeNull()
        ->and($report->needsAttention())->toBeTrue();
});

it('reports a tenant whose database could not be reached as unreachable', function (): void {
    $rows = [t12Row(1)];

    $report = TenantStatusReport::from($rows, [], [1 => null], t12Healthy($rows), true);

    expect($report->rows[0]->schema)->toBe(TenantStatusRow::SCHEMA_UNREACHABLE)
        ->and($report->rows[0]->pending)->toBeNull()
        ->and($report->needsAttention())->toBeTrue();
});

it('never reports a skipped schema axis as current', function (): void {
    $rows = [t12Row(1)];

    $report = TenantStatusReport::from($rows, [], [], t12Healthy($rows), false);

    expect($report->rows[0]->schema)->toBe(TenantStatusRow::SCHEMA_NOT_CHECKED)
        ->and($report->schemaChecked)->toBeFalse()
        // Not attention, because the operator asked for it; and not health
        // either, which is why the command prints "in what was checked".
        ->and($report->needsAttention())->toBeFalse();
});

it('reports every state, including the states no work runs for', function (TenantState $state): void {
    $rows = [t12Row(1, 'one', $state)];

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 1, 'pending' => 0, 'repository' => true]],
        t12Healthy($rows),
        true,
    );

    expect($report->rows[0]->state)->toBe($state->value);
})->with([
    'active' => [TenantState::Active],
    'read-only' => [TenantState::ReadOnly],
    // The two that `ots:migrate-tenants` does not cover by default, and
    // therefore the two most likely to be behind.
    'suspended' => [TenantState::Suspended],
    'exited' => [TenantState::Exited],
]);

it('puts each orphan finding on the tenant it belongs to', function (): void {
    $rows = [t12Row(1, 'one'), t12Row(2, 'two')];

    // Tenant 2's database is missing from the server, and tenant 1's is healthy.
    $orphans = OrphanReport::from(
        TenantNames::forEnvironment('production', null),
        $rows,
        ['ots_t_1'],
        ['ots_t_1' => ['migrations']],
        ['ots_t_1' => 1, 'ots_t_2' => 1],
        'migrations',
        static fn (int $id): string => OrphanReport::EVIDENCE_NONE,
    );

    $report = TenantStatusReport::from(
        $rows,
        [],
        [
            1 => ['ran' => 1, 'pending' => 0, 'repository' => true],
            2 => null,
        ],
        $orphans,
        true,
    );

    expect($report->rows[0]->findings)->toBe([])
        ->and($report->rows[1]->findings)->toBe([OrphanReport::ROW_WITHOUT_DATABASE])
        ->and($report->rows[1]->displayFindings())->toBe('row_without_database')
        ->and($report->needsAttention())->toBeTrue();
});

it('counts a leftover with no tenant row instead of naming it', function (): void {
    $rows = [t12Row(1)];

    // A schema and an account nothing claims: the two findings that have no
    // tenant, and therefore no line in this report.
    $orphans = OrphanReport::from(
        TenantNames::forEnvironment('production', null),
        $rows,
        ['ots_t_1', 'ots_t_99'],
        ['ots_t_1' => ['migrations'], 'ots_t_99' => []],
        ['ots_t_1' => 1, 'ots_t_99' => 1],
        'migrations',
        static fn (int $id): string => OrphanReport::EVIDENCE_NONE,
    );

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 1, 'pending' => 0, 'repository' => true]],
        $orphans,
        true,
    );

    expect($report->rows)->toHaveCount(1)
        ->and($report->leftoversWithoutRow)->toBe([
            OrphanReport::DATABASE_WITHOUT_ROW => 1,
            OrphanReport::ACCOUNT_WITHOUT_ROW => 1,
        ])
        ->and($report->leftoverCount())->toBe(2)
        ->and($report->needsAttention())->toBeTrue();

    // The names are nowhere in the output. ots:tenant-orphans is where they are.
    foreach ($report->tableRows() as $row) {
        expect(implode(' ', $row))->not->toContain('ots_t_99');
    }

    expect(json_encode($report->toArray(), JSON_THROW_ON_ERROR))->not->toContain('ots_t_99');
});

it('narrows what is printed and never what is classified', function (): void {
    $rows = [t12Row(1, 'one'), t12Row(2, 'two')];

    $report = TenantStatusReport::from(
        $rows,
        [2],
        [2 => ['ran' => 1, 'pending' => 0, 'repository' => true]],
        t12Healthy($rows),
        true,
    );

    // Tenant 1 is not printed, and its database is not reported as a leftover
    // either — which is what a report built from a filtered row list would do.
    expect($report->rows)->toHaveCount(1)
        ->and($report->rows[0]->id)->toBe(2)
        ->and($report->tenantsClassified)->toBe(2)
        ->and($report->narrowed)->toBeTrue()
        ->and($report->leftoversWithoutRow)->toBe([])
        ->and($report->needsAttention())->toBeFalse();
});

it('does not fail a narrowed run on another tenant leftover, and still prints it', function (): void {
    $rows = [t12Row(1)];

    // A schema nothing claims, which a whole-platform run fails on.
    $orphans = OrphanReport::from(
        TenantNames::forEnvironment('production', null),
        $rows,
        ['ots_t_1', 'ots_t_98'],
        ['ots_t_1' => ['migrations'], 'ots_t_98' => []],
        ['ots_t_1' => 1],
        'migrations',
        static fn (int $id): string => OrphanReport::EVIDENCE_NONE,
    );

    $schemas = [1 => ['ran' => 1, 'pending' => 0, 'repository' => true]];

    $narrowed = TenantStatusReport::from($rows, [1], $schemas, $orphans, true);
    $whole = TenantStatusReport::from($rows, [], $schemas, $orphans, true);

    // Printed in both, and the exit code differs: a runbook step that asked
    // about one practice is not failed by another practice's orphan.
    expect($narrowed->leftoversWithoutRow)->toBe([OrphanReport::DATABASE_WITHOUT_ROW => 1])
        ->and($narrowed->needsAttention())->toBeFalse()
        ->and($whole->leftoversWithoutRow)->toBe([OrphanReport::DATABASE_WITHOUT_ROW => 1])
        ->and($whole->needsAttention())->toBeTrue();
});

it('fails a narrowed run on the named tenant own trouble', function (): void {
    $rows = [t12Row(1)];

    $report = TenantStatusReport::from($rows, [1], [1 => null], t12Healthy($rows), true);

    expect($report->narrowed)->toBeTrue()
        ->and($report->needsAttention())->toBeTrue();
});

it('carries no practice name, database name or MySQL account in the table or the json', function (): void {
    $rows = [[
        'id' => 1,
        'subdomain' => 'quarryfield',
        'database' => 'ots_t_1',
        'db_username' => 'ots_t_1',
        'state' => TenantState::Active->value,
    ]];

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 1, 'pending' => 0, 'repository' => true]],
        t12Healthy($rows),
        true,
    );

    $table = implode(' ', array_map(
        static fn (array $row): string => implode(' ', $row),
        $report->tableRows(),
    ));

    $json = json_encode($report->toArray(), JSON_THROW_ON_ERROR);

    // The tenant is named by id and subdomain and by nothing else (decision
    // 0015, AGENTS.md rules 11 and 12). The two infrastructure names are not
    // filtered out of this report — they are never put in it.
    expect($table)->toContain('quarryfield')
        ->and($table)->not->toContain('ots_t_1')
        ->and($json)->not->toContain('ots_t_1')
        ->and($json)->not->toContain('db_username');
});

it('prints an off-pattern subdomain as an invalid name', function (): void {
    $rows = [[
        'id' => 1,
        'subdomain' => "one\nDROP",
        'database' => 'ots_t_1',
        'db_username' => 'ots_t_1',
        'state' => TenantState::Active->value,
    ]];

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 1, 'pending' => 0, 'repository' => true]],
        t12Healthy($rows),
        true,
    );

    // A report is read in a terminal, and a subdomain that fails the pattern
    // reached the row by some route other than this framework.
    expect($report->rows[0]->displaySubdomain())->toBe('(invalid name)')
        ->and($report->tableRows()[0][1])->toBe('(invalid name)')
        ->and(json_encode($report->toArray(), JSON_THROW_ON_ERROR))->not->toContain('DROP');
});

it('keeps the accounts-checked flag the orphan report carries', function (): void {
    $rows = [t12Row(1)];

    $orphans = OrphanReport::from(
        TenantNames::forEnvironment('production', null),
        $rows,
        ['ots_t_1'],
        ['ots_t_1' => ['migrations']],
        null,
        'migrations',
        static fn (int $id): string => OrphanReport::EVIDENCE_NONE,
    );

    $report = TenantStatusReport::from(
        $rows,
        [],
        [1 => ['ran' => 1, 'pending' => 0, 'repository' => true]],
        $orphans,
        true,
    );

    expect($report->accountsChecked)->toBeFalse()
        ->and($report->toArray()['accounts_checked'])->toBeFalse()
        ->and($report->needsAttention())->toBeFalse();
});

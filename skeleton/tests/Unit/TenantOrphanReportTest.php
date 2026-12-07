<?php

declare(strict_types=1);

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Tenancy\OrphanFinding;
use OpenTibbStack\Core\Tenancy\OrphanReport;
use OpenTibbStack\Core\Tenancy\TenantNames;

/*
 * What the orphan detector counts as a leftover (Phase 1 task T6a).
 *
 * Every one of the ten findings is decided here, with no database and no
 * application: `OrphanReport` is handed the rows, the schemas, the tables and
 * the accounts and returns findings. That is the whole reason it holds no
 * connection.
 *
 * **The zero-findings and "clean server" cases live only in this file.** The
 * development MySQL server this suite runs against holds hundreds of empty
 * `ots_t_<id>_testing` schemas left by earlier runs — nothing can drop a tenant
 * database (task T-A1) — and tenant ids are reused after a refresh. A real-MySQL
 * test asserting "no findings" or "exit 0" would therefore be asserting
 * something about the machine rather than about the code. In here the inventory
 * is a literal, so an empty report is a statement about the classifier.
 */

/**
 * The naming convention the tests use: the testing environment, so every name
 * ends in `_testing`, exactly as `phpunit.xml` configures the real suite.
 */
function t6aNames(): TenantNames
{
    return TenantNames::forEnvironment('testing', '_testing');
}

/**
 * One tenant row, in the shape the classifier takes.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{id: int, subdomain: string, database: string, db_username: string, state: string}
 */
function t6aRow(int $id, array $overrides = []): array
{
    $names = t6aNames();

    /** @var array{id: int, subdomain: string, database: string, db_username: string, state: string} $row */
    $row = array_merge([
        'id' => $id,
        'subdomain' => 'practice-'.$id,
        'database' => $names->database($id),
        'db_username' => $names->account($id),
        'state' => TenantState::Active->value,
    ], $overrides);

    return $row;
}

/**
 * Classify one situation.
 *
 * @param  list<array{id: int, subdomain: string, database: string, db_username: string, state: string}>  $rows
 * @param  list<string>  $schemas
 * @param  array<string, list<string>>  $tables
 * @param  array<string, int>|null  $accounts
 */
function t6aReport(
    array $rows,
    array $schemas,
    array $tables = [],
    ?array $accounts = [],
    string $evidence = OrphanReport::EVIDENCE_NONE,
): OrphanReport {
    return OrphanReport::from(
        t6aNames(),
        $rows,
        $schemas,
        $tables,
        $accounts,
        'migrations',
        static fn (int $tenantId): string => $evidence,
    );
}

/**
 * The finding keys a report holds, in report order.
 *
 * @return list<string>
 */
function t6aFindings(OrphanReport $report): array
{
    return array_map(
        static fn (OrphanFinding $finding): string => $finding->finding,
        $report->findings,
    );
}

it('reports nothing for a healthy tenant', function (): void {
    $report = t6aReport(
        [t6aRow(7)],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['migrations']],
        ['ots_t_7_testing' => 1],
    );

    expect($report->isEmpty())->toBeTrue()
        ->and($report->accountsChecked)->toBeTrue()
        ->and($report->counts())->toBe([])
        ->and($report->tableRows())->toBe([]);
});

it('reports a database no tenant row claims', function (): void {
    $report = t6aReport([], ['ots_t_7_testing']);

    expect(t6aFindings($report))->toBe([OrphanReport::DATABASE_WITHOUT_ROW])
        ->and($report->findings[0]->database)->toBe('ots_t_7_testing')
        ->and($report->findings[0]->tenantId)->toBeNull()
        ->and($report->findings[0]->subdomain)->toBeNull();
});

it('reports a tenant row whose database is not on the server', function (): void {
    $report = t6aReport([t6aRow(7)], [], [], ['ots_t_7_testing' => 1]);

    expect(t6aFindings($report))->toBe([OrphanReport::ROW_WITHOUT_DATABASE])
        ->and($report->findings[0]->tenantId)->toBe(7);
});

it('reports an account no tenant row claims, and how many hosts it exists at', function (): void {
    $report = t6aReport([], [], [], ['ots_t_7_testing' => 2]);

    expect(t6aFindings($report))->toBe([OrphanReport::ACCOUNT_WITHOUT_ROW])
        ->and($report->findings[0]->account)->toBe('ots_t_7_testing')
        ->and($report->findings[0]->detail)->toContain('2 hosts');
});

it('reports a tenant row whose MySQL account does not exist', function (): void {
    $report = t6aReport(
        [t6aRow(7)],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['migrations']],
        [],
    );

    expect(t6aFindings($report))->toBe([OrphanReport::ROW_WITHOUT_ACCOUNT]);
});

it('counts an account that exists at several hosts as existing', function (): void {
    $report = t6aReport(
        [t6aRow(7)],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['migrations']],
        ['ots_t_7_testing' => 3],
    );

    expect($report->isEmpty())->toBeTrue();
});

it('reports a database that exists and holds no table', function (): void {
    $report = t6aReport([t6aRow(7)], ['ots_t_7_testing'], [], ['ots_t_7_testing' => 1]);

    expect(t6aFindings($report))->toBe([OrphanReport::EMPTY_DATABASE]);
});

it('reports a database holding tables but not the migration repository', function (): void {
    $report = t6aReport(
        [t6aRow(7)],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['patients', 'appointments']],
        ['ots_t_7_testing' => 1],
    );

    expect(t6aFindings($report))->toBe([OrphanReport::PARTIAL_SCHEMA])
        ->and($report->findings[0]->detail)->toContain('2 table(s)');
});

it('uses the configured migration repository table name rather than a literal', function (): void {
    $report = OrphanReport::from(
        t6aNames(),
        [t6aRow(7)],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['ots_migrations']],
        ['ots_t_7_testing' => 1],
        'ots_migrations',
        static fn (int $tenantId): string => OrphanReport::EVIDENCE_NONE,
    );

    expect($report->isEmpty())->toBeTrue();
});

it('reports a suspended row with something missing as an incomplete creation', function (): void {
    $report = t6aReport(
        [t6aRow(7, ['state' => TenantState::Suspended->value])],
        ['ots_t_7_testing'],
        [],
        ['ots_t_7_testing' => 1],
    );

    expect(t6aFindings($report))->toBe([
        OrphanReport::SUSPENDED_INCOMPLETE,
        OrphanReport::EMPTY_DATABASE,
    ])
        ->and($report->findings[0]->detail)->toContain('schema');
});

it('names every missing thing on a suspended row', function (): void {
    $report = t6aReport(
        [t6aRow(7, ['state' => TenantState::Suspended->value])],
        [],
        [],
        [],
    );

    expect($report->findings[0]->finding)->toBe(OrphanReport::SUSPENDED_INCOMPLETE)
        ->and($report->findings[0]->detail)->toContain('database')
        ->and($report->findings[0]->detail)->toContain('account');
});

it('reports a suspended row with nothing missing, with the audit evidence it found', function (
    string $evidence,
): void {
    $report = t6aReport(
        [t6aRow(7, ['state' => TenantState::Suspended->value])],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['migrations']],
        ['ots_t_7_testing' => 1],
        $evidence,
    );

    expect(t6aFindings($report))->toBe([OrphanReport::SUSPENDED_COMPLETE])
        ->and($report->findings[0]->detail)->toContain('audit: '.$evidence);
})->with([
    OrphanReport::EVIDENCE_ACTIVATION,
    OrphanReport::EVIDENCE_NONE,
    OrphanReport::EVIDENCE_UNREADABLE,
]);

it('says so when a suspended row looks complete but the accounts were not checked', function (): void {
    $report = t6aReport(
        [t6aRow(7, ['state' => TenantState::Suspended->value])],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['migrations']],
        null,
    );

    expect(t6aFindings($report))->toBe([OrphanReport::SUSPENDED_COMPLETE])
        ->and($report->findings[0]->detail)->toContain('account axis was not checked');
});

it('reports a row still carrying a creation placeholder, and checks nothing else for it', function (): void {
    $report = t6aReport(
        [t6aRow(7, ['database' => TenantNames::PLACEHOLDER_PREFIX.'abc123', 'state' => TenantState::Suspended->value])],
        [],
        [],
        [],
    );

    expect(t6aFindings($report))->toBe([OrphanReport::PLACEHOLDER_NAMES]);
});

it('reports a row whose names are not the ones its id derives, and checks nothing else for it', function (): void {
    $report = t6aReport(
        [t6aRow(7, ['database' => 'ots_t_9_testing'])],
        [],
        [],
        [],
    );

    expect(t6aFindings($report))->toBe([OrphanReport::NAME_MISMATCH]);
});

it('does not report a schema a mismatched row still claims', function (): void {
    $report = t6aReport(
        [t6aRow(7, ['database' => 'ots_t_9_testing'])],
        ['ots_t_9_testing'],
        ['ots_t_9_testing' => ['migrations']],
        ['ots_t_7_testing' => 1],
    );

    expect(t6aFindings($report))->toBe([OrphanReport::NAME_MISMATCH]);
});

it('ignores every schema and account that is not a tenant name in this environment', function (): void {
    $report = t6aReport(
        [],
        [
            'mysql',
            'sys',
            'information_schema',
            'performance_schema',
            'ots_landlord',
            'ots_testing',
            'ots_tenant_a_testing',
            'otsXtY5_testing',
            'ots_t_7',
            'ots_t_0_testing',
            'ots_t_7_other',
            'some_customer_database',
        ],
        [],
        [
            'mysql.sys' => 1,
            'ots' => 1,
            'ots_t_a_testing' => 1,
            'ots_t_7' => 1,
        ],
    );

    expect($report->isEmpty())->toBeTrue();
});

it('neither reports nor rules out the account findings when the accounts were not read', function (): void {
    $report = t6aReport(
        [t6aRow(7)],
        ['ots_t_7_testing'],
        ['ots_t_7_testing' => ['migrations']],
        null,
    );

    expect($report->isEmpty())->toBeTrue()
        ->and($report->accountsChecked)->toBeFalse()
        ->and($report->toArray()['accounts_checked'])->toBeFalse();
});

it('reports findings in a fixed order, worst invariant first', function (): void {
    $report = t6aReport(
        [
            t6aRow(1),
            t6aRow(2, ['database' => TenantNames::PLACEHOLDER_PREFIX.'aaaa']),
            t6aRow(3, ['db_username' => 'ots_t_99_testing']),
        ],
        ['ots_t_4_testing'],
        [],
        [],
    );

    expect(t6aFindings($report))->toBe([
        OrphanReport::PLACEHOLDER_NAMES,
        OrphanReport::NAME_MISMATCH,
        OrphanReport::ROW_WITHOUT_DATABASE,
        OrphanReport::ROW_WITHOUT_ACCOUNT,
        OrphanReport::DATABASE_WITHOUT_ROW,
    ]);
});

it('counts the findings it reports and omits the ones it did not', function (): void {
    $report = t6aReport([], ['ots_t_1_testing', 'ots_t_2_testing']);

    expect($report->counts())->toBe([OrphanReport::DATABASE_WITHOUT_ROW => 2])
        ->and($report->toArray()['total'])->toBe(2);
});

it('prints a name no OTS code could have built as an invalid name, in the table and in the JSON', function (): void {
    $finding = new OrphanFinding(
        OrphanReport::NAME_MISMATCH,
        7,
        "practice\e[31m",
        'ots_t_7`; drop',
        "ots'@'%",
        'detail',
    );

    expect($finding->displayDatabase())->toBe(OrphanFinding::INVALID_NAME)
        ->and($finding->displayAccount())->toBe(OrphanFinding::INVALID_NAME)
        ->and($finding->displaySubdomain())->toBe(OrphanFinding::INVALID_NAME)
        ->and($finding->toArray()['database'])->toBe(OrphanFinding::INVALID_NAME)
        ->and($finding->toArray()['account'])->toBe(OrphanFinding::INVALID_NAME)
        ->and($finding->toArray()['subdomain'])->toBe(OrphanFinding::INVALID_NAME);
});

it('prints only the six fields a finding is allowed to carry', function (): void {
    $report = t6aReport([t6aRow(7)], [], [], []);

    expect(array_keys($report->findings[0]->toArray()))->toBe([
        'finding',
        'tenant_id',
        'subdomain',
        'database',
        'account',
        'detail',
    ]);
});

it('reports a leftover with no row by name, because it has no id or subdomain to be called by', function (): void {
    $report = t6aReport([], ['ots_t_7_testing'], [], ['ots_t_7_testing' => 1]);

    $rows = $report->tableRows();

    expect($rows[0][1])->toBe('-')
        ->and($rows[0][2])->toBe('-')
        ->and($rows[0][3])->toBe('ots_t_7_testing');
});

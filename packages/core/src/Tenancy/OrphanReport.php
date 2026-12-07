<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Closure;
use OpenTibbStack\Core\Enums\TenantState;
use RuntimeException;

/**
 * Compares the landlord `tenants` table against what is actually on the MySQL
 * server, and says what does not line up (Phase 1 deliverable 4, task T6a).
 *
 * This class decides what an orphan is. It holds no connection, runs no query
 * and reads no configuration: it is handed the rows, the schemas, the tables
 * and the accounts and returns findings, which is what makes every one of the
 * ten findings testable without a database. `TenantObjectInventory` is the half
 * that reads the server; `TenantOrphansCommand` is the half that wires them
 * together and prints.
 *
 * ## What healthy looks like
 *
 * One `tenants` row, `state` `active`, `database` and `db_username` exactly the
 * names `TenantNames` derives from that row's own id, that schema present, the
 * migration repository table inside it — `TenantMigrations::runFor()` creates
 * the repository even when the migration folder is empty, so every tenant OTS
 * created has it — and the account present.
 *
 * Anything else is one of the findings below.
 *
 * ## The findings, and which failure leaves each
 *
 * Creating a tenant is six steps that cannot share a transaction (see
 * `TenantCreationStep`), and what is left behind differs at every one of them.
 *
 * | Finding | Which failure leaves it |
 * | --- | --- |
 * | {@see self::DATABASE_WITHOUT_ROW} | none of the creation paths: the row is never deleted. A landlord database restored from a backup older than the server's schemas, a row deleted by hand, or a test run — every real-tenant test leaves an empty schema, because nothing can drop one |
 * | {@see self::ROW_WITHOUT_DATABASE} | the `database` step, or a schema dropped by hand outside OTS |
 * | {@see self::ACCOUNT_WITHOUT_ROW} | a rollback whose `dropAccount()` failed — it is best effort and only reports — or the same restored-landlord case |
 * | {@see self::ROW_WITHOUT_ACCOUNT} | the `account` step, or the `grants` and `migrations` steps where the rollback did drop the account |
 * | {@see self::EMPTY_DATABASE} | the signature leftover: the `account` or `grants` step, or the `migrations` step where `dropAllTables()` removed everything |
 * | {@see self::PARTIAL_SCHEMA} | the `migrations` step where `dropAllTables()` partly failed, or skipped a table it could not name safely |
 * | {@see self::SUSPENDED_INCOMPLETE} | any failure from `database` to `migrations`: a suspended row with something actually missing |
 * | {@see self::SUSPENDED_COMPLETE} | the `activation` step — or a deliberate suspension for non-payment, which is not a fault at all. Not decidable from MySQL; see below |
 * | {@see self::PLACEHOLDER_NAMES} | unreachable by design. Both placeholders are replaced inside one landlord transaction, so nothing outside it can see one |
 * | {@see self::NAME_MISMATCH} | unreachable by design. A hand-edited row, a restore, or an import |
 *
 * The last two are reported precisely because they cannot happen: if one is
 * ever seen, an invariant this framework relies on is broken and nothing else
 * would say so.
 *
 * ## Why a suspended tenant needs the audit log
 *
 * `suspended` is both the state a tenant is held in for the whole of its
 * creation and the state a platform admin moves a practice to for non-payment
 * (decision 0008). A suspended row with nothing missing is therefore either a
 * creation that failed at its last step or a perfectly correct business
 * decision, and MySQL cannot tell which.
 *
 * So the caller supplies an evidence resolver, which looks for a
 * `tenant.creation_failed` entry for that tenant at the `activation` step. The
 * finding carries what it found and never asserts more than that: the audit
 * write on that path is itself tolerant of failure (see
 * `CreateTenant::auditFailure()`), so "no entry" is evidence and not proof.
 *
 * ## A row that does not pass the naming check is reported once and dropped
 *
 * A placeholder or mismatched row stops there: no database or account finding
 * is derived from it. Those findings mean "the thing this row names is not
 * there", and a row whose names are not the ones it should have is not a
 * question about MySQL — it is a question about the row.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class OrphanReport
{
    /**
     * A schema named like a tenant database that no tenant row claims.
     */
    public const string DATABASE_WITHOUT_ROW = 'database_without_row';

    /**
     * A tenant row whose database is not on the server.
     */
    public const string ROW_WITHOUT_DATABASE = 'row_without_database';

    /**
     * A MySQL account named like a tenant account that no tenant row claims.
     */
    public const string ACCOUNT_WITHOUT_ROW = 'account_without_row';

    /**
     * A tenant row whose MySQL account does not exist.
     */
    public const string ROW_WITHOUT_ACCOUNT = 'row_without_account';

    /**
     * A tenant's database exists and holds no table at all.
     */
    public const string EMPTY_DATABASE = 'empty_database';

    /**
     * A tenant's database holds tables but not the migration repository, so
     * nothing can tell what schema it is on.
     */
    public const string PARTIAL_SCHEMA = 'partial_schema';

    /**
     * A suspended row with something missing: a failed creation.
     */
    public const string SUSPENDED_INCOMPLETE = 'suspended_incomplete';

    /**
     * A suspended row with nothing missing: a failed activation, or a
     * deliberate suspension.
     */
    public const string SUSPENDED_COMPLETE = 'suspended_complete';

    /**
     * A row still carrying a creation placeholder in a name column.
     */
    public const string PLACEHOLDER_NAMES = 'placeholder_names';

    /**
     * A row whose names are not the ones its own id derives.
     */
    public const string NAME_MISMATCH = 'name_mismatch';

    /**
     * Audit evidence values for {@see self::SUSPENDED_COMPLETE}.
     *
     * `UNREADABLE` covers both a missing audit table and an entry whose
     * encrypted context cannot be decrypted — a key reference this
     * installation cannot resolve fails closed (decision 0016).
     */
    public const string EVIDENCE_ACTIVATION = 'activation';

    public const string EVIDENCE_NONE = 'none';

    public const string EVIDENCE_UNREADABLE = 'unreadable';

    /**
     * The order findings are reported in. Deliberate rather than alphabetical:
     * the two unreachable-by-design findings come first because they mean an
     * invariant is broken, then the rows, then the server-side leftovers, which
     * on a development machine are the many.
     *
     * @var list<string>
     */
    private const array ORDER = [
        self::PLACEHOLDER_NAMES,
        self::NAME_MISMATCH,
        self::SUSPENDED_INCOMPLETE,
        self::SUSPENDED_COMPLETE,
        self::ROW_WITHOUT_DATABASE,
        self::ROW_WITHOUT_ACCOUNT,
        self::PARTIAL_SCHEMA,
        self::EMPTY_DATABASE,
        self::DATABASE_WITHOUT_ROW,
        self::ACCOUNT_WITHOUT_ROW,
    ];

    /**
     * @param  list<OrphanFinding>  $findings  In {@see self::ORDER}.
     * @param  bool  $accountsChecked  False when the MySQL account axis was not
     *                                 read, in which case
     *                                 {@see self::ACCOUNT_WITHOUT_ROW} and
     *                                 {@see self::ROW_WITHOUT_ACCOUNT} are
     *                                 neither reported nor ruled out.
     */
    private function __construct(
        public array $findings,
        public bool $accountsChecked,
    ) {}

    /**
     * Classify one server against one set of tenant rows.
     *
     * @param  TenantNames  $names  The naming convention for the environment
     *                              this runs in. The only thing that decides
     *                              whether a schema or an account is OTS's, so
     *                              a run in one environment never reports
     *                              another environment's objects.
     * @param  list<array{id: int, subdomain: string, database: string, db_username: string, state: string}>  $rows
     * @param  list<string>  $schemas  Every schema on the server, unfiltered.
     * @param  array<string, list<string>>  $tablesBySchema  Tables per schema. A
     *                                                       schema with no
     *                                                       tables is absent
     *                                                       rather than empty.
     * @param  array<string, int>|null  $accountHosts  Host count per account
     *                                                 name, or null when the
     *                                                 account axis was not
     *                                                 read.
     * @param  string  $migrationsTable  The migration repository table name, as
     *                                   the migrator is configured, never a
     *                                   literal.
     * @param  Closure(int): string  $auditEvidence  Resolves one of the
     *                                               `EVIDENCE_*` values for a
     *                                               tenant id. Called only for
     *                                               a suspended row with
     *                                               nothing missing.
     */
    public static function from(
        TenantNames $names,
        array $rows,
        array $schemas,
        array $tablesBySchema,
        ?array $accountHosts,
        string $migrationsTable,
        Closure $auditEvidence,
    ): self {
        $ourSchemas = [];

        foreach ($schemas as $schema) {
            if ($names->matches($schema)) {
                $ourSchemas[$schema] = true;
            }
        }

        $ourAccounts = [];

        foreach ($accountHosts ?? [] as $account => $hosts) {
            if ($names->matches($account)) {
                $ourAccounts[$account] = $hosts;
            }
        }

        /** @var list<OrphanFinding> $findings */
        $findings = [];

        // Claimed by a row whatever is wrong with that row: a schema a row
        // points at is not an unclaimed leftover, even when the row should not
        // have been pointing at it.
        $claimedSchemas = [];
        $claimedAccounts = [];

        foreach ($rows as $row) {
            $claimedSchemas[$row['database']] = true;
            $claimedAccounts[$row['db_username']] = true;

            foreach (self::forRow($names, $row, $ourSchemas, $tablesBySchema, $ourAccounts, $accountHosts !== null, $migrationsTable, $auditEvidence) as $finding) {
                $findings[] = $finding;
            }
        }

        foreach (array_keys($ourSchemas) as $schema) {
            if (! isset($claimedSchemas[$schema])) {
                $findings[] = new OrphanFinding(
                    self::DATABASE_WITHOUT_ROW,
                    null,
                    null,
                    $schema,
                    null,
                    'no tenant row names this database',
                );
            }
        }

        foreach ($ourAccounts as $account => $hosts) {
            if (! isset($claimedAccounts[$account])) {
                $findings[] = new OrphanFinding(
                    self::ACCOUNT_WITHOUT_ROW,
                    null,
                    null,
                    null,
                    $account,
                    $hosts > 1
                        ? 'no tenant row names this account; it exists at '.$hosts.' hosts'
                        : 'no tenant row names this account',
                );
            }
        }

        return new self(self::sorted($findings), $accountHosts !== null);
    }

    public function isEmpty(): bool
    {
        return $this->findings === [];
    }

    /**
     * How many of each finding, in report order, omitting the findings that did
     * not occur.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [];

        foreach (self::ORDER as $finding) {
            $counts[$finding] = 0;
        }

        foreach ($this->findings as $finding) {
            $counts[$finding->finding] = ($counts[$finding->finding] ?? 0) + 1;
        }

        return array_filter($counts, static fn (int $count): bool => $count > 0);
    }

    /**
     * The rows of the printed table.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    public function tableRows(): array
    {
        $rows = [];

        foreach ($this->findings as $finding) {
            $rows[] = [
                $finding->finding,
                $finding->displayTenantId(),
                $finding->displaySubdomain(),
                $finding->displayDatabase(),
                $finding->displayAccount(),
                $finding->detail,
            ];
        }

        return $rows;
    }

    /**
     * The whole report as the `--json` output carries it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'accounts_checked' => $this->accountsChecked,
            'total' => count($this->findings),
            'counts' => $this->counts(),
            'findings' => array_map(
                static fn (OrphanFinding $finding): array => $finding->toArray(),
                $this->findings,
            ),
        ];
    }

    /**
     * Every finding one tenant row produces.
     *
     * @param  array{id: int, subdomain: string, database: string, db_username: string, state: string}  $row
     * @param  array<string, true>  $ourSchemas
     * @param  array<string, list<string>>  $tablesBySchema
     * @param  array<string, int>  $ourAccounts
     * @param  Closure(int): string  $auditEvidence
     * @return list<OrphanFinding>
     */
    private static function forRow(
        TenantNames $names,
        array $row,
        array $ourSchemas,
        array $tablesBySchema,
        array $ourAccounts,
        bool $accountsChecked,
        string $migrationsTable,
        Closure $auditEvidence,
    ): array {
        $id = $row['id'];
        $database = $row['database'];
        $account = $row['db_username'];

        if (str_starts_with($database, TenantNames::PLACEHOLDER_PREFIX)
            || str_starts_with($account, TenantNames::PLACEHOLDER_PREFIX)) {
            return [new OrphanFinding(
                self::PLACEHOLDER_NAMES,
                $id,
                $row['subdomain'],
                $database,
                $account,
                'a creation placeholder is still in a name column, which is only ever visible inside one '
                    .'landlord transaction',
            )];
        }

        $expected = self::expectedNames($names, $id);

        if ($expected === null || $database !== $expected[0] || $account !== $expected[1]) {
            return [new OrphanFinding(
                self::NAME_MISMATCH,
                $id,
                $row['subdomain'],
                $database,
                $account,
                'the names on this row are not the ones its own id derives, so nothing else was checked for it',
            )];
        }

        /** @var list<OrphanFinding> $findings */
        $findings = [];

        /** @var list<string> $missing */
        $missing = [];

        if (! isset($ourSchemas[$database])) {
            $findings[] = new OrphanFinding(
                self::ROW_WITHOUT_DATABASE,
                $id,
                $row['subdomain'],
                $database,
                $account,
                'the database this row names is not on this server',
            );

            $missing[] = 'database';
        } else {
            $tables = $tablesBySchema[$database] ?? [];

            if ($tables === []) {
                $findings[] = new OrphanFinding(
                    self::EMPTY_DATABASE,
                    $id,
                    $row['subdomain'],
                    $database,
                    $account,
                    'the database exists and holds no table',
                );

                $missing[] = 'schema';
            } elseif (! in_array($migrationsTable, $tables, true)) {
                $findings[] = new OrphanFinding(
                    self::PARTIAL_SCHEMA,
                    $id,
                    $row['subdomain'],
                    $database,
                    $account,
                    'the database holds '.count($tables).' table(s) but not the migration repository',
                );

                $missing[] = 'migration repository';
            }
        }

        if ($accountsChecked && ! isset($ourAccounts[$account])) {
            $findings[] = new OrphanFinding(
                self::ROW_WITHOUT_ACCOUNT,
                $id,
                $row['subdomain'],
                $database,
                $account,
                'the MySQL account this row names does not exist',
            );

            $missing[] = 'account';
        }

        if ($row['state'] !== TenantState::Suspended->value) {
            return $findings;
        }

        if ($missing !== []) {
            $findings[] = new OrphanFinding(
                self::SUSPENDED_INCOMPLETE,
                $id,
                $row['subdomain'],
                $database,
                $account,
                'suspended with something missing: '.implode(', ', $missing),
            );

            return $findings;
        }

        $findings[] = new OrphanFinding(
            self::SUSPENDED_COMPLETE,
            $id,
            $row['subdomain'],
            $database,
            $account,
            'suspended with nothing missing; audit: '.$auditEvidence($id)
                .($accountsChecked ? '' : '; the account axis was not checked'),
        );

        return $findings;
    }

    /**
     * The database and account names a row's own id derives, or null when the
     * id cannot produce them at all.
     *
     * `TenantNames` refuses an id below 1 and a name too long for MySQL. Either
     * means the row cannot be checked against the convention, which is reported
     * as a mismatch rather than thrown: the detector reports and never fails on
     * one bad row.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function expectedNames(TenantNames $names, int $id): ?array
    {
        try {
            return [$names->database($id), $names->account($id)];
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @param  list<OrphanFinding>  $findings
     * @return list<OrphanFinding>
     */
    private static function sorted(array $findings): array
    {
        usort($findings, static function (OrphanFinding $a, OrphanFinding $b): int {
            $order = array_search($a->finding, self::ORDER, true) <=> array_search($b->finding, self::ORDER, true);

            if ($order !== 0) {
                return $order;
            }

            return [$a->tenantId ?? PHP_INT_MAX, $a->database ?? '', $a->account ?? '']
                <=> [$b->tenantId ?? PHP_INT_MAX, $b->database ?? '', $b->account ?? ''];
        });

        return $findings;
    }
}

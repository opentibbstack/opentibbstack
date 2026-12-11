<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * One line per tenant: its state, whether its schema is current, and whether
 * anything of its is orphaned (Phase 1 task T12).
 *
 * The MASTERPLAN open item this closes asks for "which tenants are behind" as
 * "a report of the same shape as the T6a orphan detector", so this is that shape
 * and not a new one: a classifier that holds no connection, runs no query and
 * reads no configuration, handed everything it needs and returning rows. The
 * halves around it are the same halves the orphan detector has —
 * `TenantObjectInventory` reads the server, `TenantMigrations::statusFor()` reads
 * each tenant's own migration repository, and `TenantStatusCommand` wires them
 * together and prints.
 *
 * It composes `OrphanReport` rather than re-deriving anything from it. There is
 * one definition of an orphan in this repository and it is that class.
 *
 * ## It is a report, and reports nothing it was not given
 *
 * No repair, no suggestion, no state change, no driver message. The command it
 * serves writes nothing at all — not even an audit entry, for the reason
 * `TenantOrphansCommand` gives.
 *
 * ## Which tenants are printed, and which are classified
 *
 * Every tenant row is classified, always; only the selected ones are printed.
 * That is deliberate rather than wasteful: a `database_without_row` finding
 * means "no tenant row names this database", and deriving it from a filtered
 * list of rows would report every unselected tenant's database as a leftover.
 * So `--tenant` narrows the printed rows and never the classification.
 *
 * ## The three axes, and what "not checked" means
 *
 * The schema axis (`--skip-schema`) and the account axis (`--skip-accounts`) can
 * each be left out. Neither absence is ever reported as a clean result:
 * {@see TenantStatusRow::SCHEMA_NOT_CHECKED} is its own word, the accounts flag
 * travels on the `OrphanReport` exactly as the orphan command prints it, and
 * {@see self::needsAttention()} counts neither as attention nor as proof of
 * health. Exit 0 from a run with an axis left out means "nothing found in what
 * was checked", which is what the command prints.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class TenantStatusReport
{
    /**
     * `$leftoversWithoutRow` counts the findings that have no tenant row at all
     * rather than naming them: a status row is a tenant, and those have none, so
     * the footer counts them and points at `ots:tenant-orphans` for the names.
     * `$tenantsClassified` is every tenant row, not only the printed ones.
     *
     * @param  list<TenantStatusRow>  $rows  The selected tenants, in id order.
     * @param  array<string, int>  $leftoversWithoutRow  Count per finding.
     * @param  bool  $schemaChecked  False when `--skip-schema` was passed.
     * @param  bool  $accountsChecked  Carried from the `OrphanReport`.
     * @param  int  $tenantsClassified  How many tenant rows were classified.
     * @param  bool  $narrowed  Whether `--tenant` named the tenants to print.
     */
    private function __construct(
        public array $rows,
        public array $leftoversWithoutRow,
        public bool $schemaChecked,
        public bool $accountsChecked,
        public int $tenantsClassified,
        public bool $narrowed,
    ) {}

    /**
     * Classify one set of tenant rows against one orphan report and one set of
     * per-tenant schema readings.
     *
     * `$rows` holds every tenant row, in id order. `database` and `db_username`
     * are in it because the orphan classifier compares them against the naming
     * convention; neither is ever carried onto a status row or printed.
     *
     * In `$schemas`, keyed by tenant id: null means that tenant's own MySQL
     * account could not reach that tenant's own database, and a missing key
     * means the schema axis was not read for it.
     *
     * @param  list<array{id: int, subdomain: string, database: string, db_username: string, state: string}>  $rows
     * @param  list<int>  $selectedIds  The tenants to print. Empty prints all.
     * @param  array<int, array{ran: int, pending: int, repository: bool}|null>  $schemas
     * @param  bool  $schemaChecked  False when `--skip-schema` was passed.
     */
    public static function from(
        array $rows,
        array $selectedIds,
        array $schemas,
        OrphanReport $orphans,
        bool $schemaChecked,
    ): self {
        $findings = [];
        $leftovers = [];

        foreach ($orphans->findings as $finding) {
            if ($finding->tenantId === null) {
                $leftovers[$finding->finding] = ($leftovers[$finding->finding] ?? 0) + 1;

                continue;
            }

            // The findings arrive in the orphan report's own order, so the list
            // per tenant keeps that order without being sorted again.
            $findings[$finding->tenantId][] = $finding->finding;
        }

        $statusRows = [];

        foreach ($rows as $row) {
            if ($selectedIds !== [] && ! in_array($row['id'], $selectedIds, true)) {
                continue;
            }

            [$schema, $pending] = self::schemaFor($schemaChecked, $schemas, $row['id']);

            $statusRows[] = new TenantStatusRow(
                id: $row['id'],
                subdomain: $row['subdomain'],
                state: $row['state'],
                schema: $schema,
                pending: $pending,
                findings: $findings[$row['id']] ?? [],
            );
        }

        return new self(
            rows: $statusRows,
            leftoversWithoutRow: $leftovers,
            schemaChecked: $schemaChecked,
            accountsChecked: $orphans->accountsChecked,
            tenantsClassified: count($rows),
            narrowed: $selectedIds !== [],
        );
    }

    /**
     * Whether anything in this report is for an operator to look at.
     *
     * Decides the exit code, so it is one statement and not one per caller.
     *
     * A leftover with no tenant row counts — unless the run was narrowed with
     * `--tenant`. An operator who asked about one practice gets that practice's
     * answer in the exit code: a runbook step that checked one tenant and
     * exited non-zero because an unrelated tenant's database is orphaned could
     * not be used in a runbook at all. The leftovers are still printed in the
     * footer either way, and a whole-platform run is the one that fails on them.
     *
     * @see TenantStatusRow::needsAttention()
     */
    public function needsAttention(): bool
    {
        if (! $this->narrowed && $this->leftoversWithoutRow !== []) {
            return true;
        }

        foreach ($this->rows as $row) {
            if ($row->needsAttention()) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many printed tenants have each schema word, omitting the words that
     * did not occur.
     *
     * In the order the words are declared on {@see TenantStatusRow}, which puts
     * the healthy one first and `not checked` last.
     *
     * @return array<string, int>
     */
    public function schemaCounts(): array
    {
        $counts = [];

        foreach (self::schemaWords() as $word) {
            $counts[$word] = 0;
        }

        foreach ($this->rows as $row) {
            $counts[$row->schema] = ($counts[$row->schema] ?? 0) + 1;
        }

        return array_filter($counts, static fn (int $count): bool => $count > 0);
    }

    /**
     * The rows of the printed table.
     *
     * Five columns, and the two the orphan table has that this one must not:
     * no database name and no MySQL account (`AGENTS.md` rules 11 and 12).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public function tableRows(): array
    {
        $rows = [];

        foreach ($this->rows as $row) {
            $rows[] = [
                (string) $row->id,
                $row->displaySubdomain(),
                $row->state,
                $row->displaySchema(),
                $row->displayFindings(),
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
            'schema_checked' => $this->schemaChecked,
            'accounts_checked' => $this->accountsChecked,
            'narrowed' => $this->narrowed,
            'tenants_classified' => $this->tenantsClassified,
            'tenants_reported' => count($this->rows),
            'schema_counts' => $this->schemaCounts(),
            'leftovers_without_row' => $this->leftoversWithoutRow,
            'tenants' => array_map(
                static fn (TenantStatusRow $row): array => $row->toArray(),
                $this->rows,
            ),
        ];
    }

    /**
     * How many leftovers have no tenant row at all, across every finding.
     */
    public function leftoverCount(): int
    {
        return array_sum($this->leftoversWithoutRow);
    }

    /**
     * One tenant's schema word and pending count.
     *
     * @param  array<int, array{ran: int, pending: int, repository: bool}|null>  $schemas
     * @return array{0: string, 1: int|null}
     */
    private static function schemaFor(bool $schemaChecked, array $schemas, int $id): array
    {
        if (! $schemaChecked || ! array_key_exists($id, $schemas)) {
            return [TenantStatusRow::SCHEMA_NOT_CHECKED, null];
        }

        $status = $schemas[$id];

        if ($status === null) {
            return [TenantStatusRow::SCHEMA_UNREACHABLE, null];
        }

        if (! $status['repository']) {
            return [TenantStatusRow::SCHEMA_NOT_MIGRATED, null];
        }

        return $status['pending'] === 0
            ? [TenantStatusRow::SCHEMA_CURRENT, 0]
            : [TenantStatusRow::SCHEMA_BEHIND, $status['pending']];
    }

    /**
     * The schema words, in report order.
     *
     * @return list<string>
     */
    private static function schemaWords(): array
    {
        return [
            TenantStatusRow::SCHEMA_CURRENT,
            TenantStatusRow::SCHEMA_BEHIND,
            TenantStatusRow::SCHEMA_NOT_MIGRATED,
            TenantStatusRow::SCHEMA_UNREACHABLE,
            TenantStatusRow::SCHEMA_NOT_CHECKED,
        ];
    }
}

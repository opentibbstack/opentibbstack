<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * One tenant's line in the status report (Phase 1 task T12).
 *
 * The counterpart of `OrphanFinding`, in the same shape and with the same
 * discipline: it carries what is printed and nothing else, and every name it
 * carries is pattern checked on the way out.
 *
 * ## What a row may hold
 *
 * The tenant `id` and `subdomain`, which are how a tenant is named (decision
 * 0015); its state; what its schema looks like; and the keys of whatever the
 * orphan detector found for that tenant.
 *
 * **Never the practice name, never the database name, never the MySQL account,
 * never anything from `db_password`, and never a reason MySQL gave.** That is
 * the difference from `OrphanFinding`, which may print a database or an account
 * because for a leftover with no tenant row the name *is* the object. Every row
 * here has a tenant row behind it, so the id and the subdomain are always
 * enough, and the two infrastructure names are left out rather than filtered
 * (`AGENTS.md` rules 11 and 12).
 *
 * ## Why the subdomain is filtered again on the way out
 *
 * For the reason `OrphanFinding` gives: a subdomain that fails the pattern
 * reached the row by some route other than this framework — a hand-edited row,
 * a restore, an import — and a report is read in a terminal, where an arbitrary
 * byte string is not safe to put.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class TenantStatusRow
{
    /**
     * Every tenant migration on disk has run inside this tenant's database.
     */
    public const string SCHEMA_CURRENT = 'current';

    /**
     * The tenant's database is behind the migrations on disk. The count is
     * printed with it.
     */
    public const string SCHEMA_BEHIND = 'behind';

    /**
     * The tenant's database holds no migration repository, so nothing in it
     * records what schema it is on. A creation that did not reach its
     * migration step leaves this (see `OrphanReport::EMPTY_DATABASE`).
     */
    public const string SCHEMA_NOT_MIGRATED = 'not migrated';

    /**
     * The tenant's own MySQL account could not reach the tenant's own database.
     * Nothing is inferred from that beyond saying so.
     */
    public const string SCHEMA_UNREACHABLE = 'unreachable';

    /**
     * `--skip-schema` was passed, so the schema axis was not read at all. Not
     * the same as `current`, and never counted as it.
     */
    public const string SCHEMA_NOT_CHECKED = 'not checked';

    /**
     * What a subdomain has to look like before it is printed: the pattern
     * `SubdomainRules` enforces at creation, as `OrphanFinding` carries it.
     */
    private const string SUBDOMAIN_PATTERN = '/\A[a-z0-9-]{1,63}\z/D';

    /**
     * @param  int  $id  The tenant id.
     * @param  string  $subdomain  As the row holds it, filtered on the way out.
     * @param  string  $state  The `TenantState` value, as the row holds it.
     * @param  string  $schema  One of the `SCHEMA_*` values above.
     * @param  int|null  $pending  How many migrations are pending, when that is
     *                             known. Null for every schema word but
     *                             {@see self::SCHEMA_CURRENT} and
     *                             {@see self::SCHEMA_BEHIND}.
     * @param  list<string>  $findings  The `OrphanReport` finding keys for this
     *                                  tenant, in report order. Keys only: the
     *                                  detail lines may name a database or an
     *                                  account, and `ots:tenant-orphans` is
     *                                  where those belong.
     */
    public function __construct(
        public int $id,
        public string $subdomain,
        public string $state,
        public string $schema,
        public ?int $pending,
        public array $findings,
    ) {}

    public function displaySubdomain(): string
    {
        return preg_match(self::SUBDOMAIN_PATTERN, $this->subdomain) === 1
            ? $this->subdomain
            : OrphanFinding::INVALID_NAME;
    }

    /**
     * The schema word as it is printed, with the pending count inside it when
     * there is one: `behind (3)`.
     */
    public function displaySchema(): string
    {
        if ($this->schema === self::SCHEMA_BEHIND && $this->pending !== null) {
            return sprintf('%s (%d)', self::SCHEMA_BEHIND, $this->pending);
        }

        return $this->schema;
    }

    public function displayFindings(): string
    {
        return $this->findings === [] ? '-' : implode(', ', $this->findings);
    }

    /**
     * Whether this row is one an operator has to look at.
     *
     * `not checked` is not attention: the operator asked for it. Every other
     * word but `current`, and any finding at all, is.
     */
    public function needsAttention(): bool
    {
        if ($this->findings !== []) {
            return true;
        }

        return ! in_array($this->schema, [self::SCHEMA_CURRENT, self::SCHEMA_NOT_CHECKED], true);
    }

    /**
     * The row as the `--json` output carries it. The same guarded subdomain the
     * table prints, so neither output can show what the other hides, and the
     * same four columns — no database name and no account name in either.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'subdomain' => $this->displaySubdomain(),
            'state' => $this->state,
            'schema' => $this->schema,
            'pending' => $this->pending,
            'findings' => $this->findings,
        ];
    }
}

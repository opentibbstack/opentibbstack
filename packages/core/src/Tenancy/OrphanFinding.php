<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * One thing the orphan detector found (Phase 1 deliverable 4, task T6a).
 *
 * A finding names an object and says what is wrong with it. It carries no
 * repair, no suggestion and no driver message: the detector reports and nothing
 * else (decision 0008 — no code path deletes a tenant database).
 *
 * ## What a finding may hold
 *
 * The tenant `id` and `subdomain`, which are how a tenant is named (decision
 * 0015), and the `database` and `db_username`, which decision 0015 lists as
 * plain infrastructure metadata. Both of the latter are needed because for a
 * leftover with no tenant row the name *is* the object: there is no id and no
 * subdomain to call it by.
 *
 * Never the practice name, never anything from `db_password`, never a value
 * from any other column of the row, and never a reason MySQL gave.
 *
 * ## Why the three names are filtered again on the way out
 *
 * Every name is printed through a pattern check rather than printed. A name
 * built by OTS always passes: `TenantNames` builds database and account names
 * from an integer and a constant prefix, and `SubdomainRules` allows lowercase
 * letters, digits and the hyphen. A name that fails the check therefore reached
 * the row by some route other than this framework — a hand-edited row, a
 * restore, an import — and is reported as `(invalid name)`, because a report is
 * read in a terminal and an arbitrary byte string is not safe to put there.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class OrphanFinding
{
    /**
     * What is printed in place of a name that is not one OTS could have built.
     */
    public const string INVALID_NAME = '(invalid name)';

    /**
     * The patterns a name has to match to be printed at all. Database and
     * account lengths are MySQL's own limits, as `TenantNames` records them;
     * the subdomain pattern is the one `SubdomainRules` enforces at creation.
     */
    private const string DATABASE_PATTERN = '/\A[A-Za-z0-9_]{1,64}\z/D';

    private const string ACCOUNT_PATTERN = '/\A[A-Za-z0-9_]{1,32}\z/D';

    private const string SUBDOMAIN_PATTERN = '/\A[a-z0-9-]{1,63}\z/D';

    /**
     * @param  string  $finding  One of the keys on {@see OrphanReport}.
     * @param  int|null  $tenantId  Null for a leftover with no tenant row.
     * @param  string|null  $subdomain  Null for a leftover with no tenant row.
     * @param  string|null  $database  Null when the finding is not about a
     *                                 database.
     * @param  string|null  $account  Null when the finding is not about an
     *                                account.
     * @param  string  $detail  A phrase this framework wrote. Never a driver
     *                          message and never a value read from a row.
     */
    public function __construct(
        public string $finding,
        public ?int $tenantId,
        public ?string $subdomain,
        public ?string $database,
        public ?string $account,
        public string $detail,
    ) {}

    /**
     * The tenant id as it is printed. A leftover with no row has none.
     */
    public function displayTenantId(): string
    {
        return $this->tenantId === null ? '-' : (string) $this->tenantId;
    }

    public function displaySubdomain(): string
    {
        return self::display($this->subdomain, self::SUBDOMAIN_PATTERN);
    }

    public function displayDatabase(): string
    {
        return self::display($this->database, self::DATABASE_PATTERN);
    }

    public function displayAccount(): string
    {
        return self::display($this->account, self::ACCOUNT_PATTERN);
    }

    /**
     * The finding as the `--json` output carries it. The same guarded names as
     * the table, so neither output can show what the other hides.
     *
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'finding' => $this->finding,
            'tenant_id' => $this->tenantId,
            'subdomain' => $this->subdomain === null ? null : $this->displaySubdomain(),
            'database' => $this->database === null ? null : $this->displayDatabase(),
            'account' => $this->account === null ? null : $this->displayAccount(),
            'detail' => $this->detail,
        ];
    }

    private static function display(?string $value, string $pattern): string
    {
        if ($value === null) {
            return '-';
        }

        return preg_match($pattern, $value) === 1 ? $value : self::INVALID_NAME;
    }
}

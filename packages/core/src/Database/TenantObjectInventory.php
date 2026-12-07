<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Reads what actually exists on the MySQL server: schemas, their tables, and
 * the accounts (Phase 1 deliverable 4, task T6a).
 *
 * The read-only counterpart of `TenantDatabaseProvisioner`. The orphan detector
 * has to compare the landlord `tenants` table against the server, and this is
 * the half that looks at the server. It creates nothing, drops nothing, grants
 * nothing and alters nothing: three `SELECT` statements and no fourth
 * statement of any kind.
 *
 * ## Why it is here and not in the console command
 *
 * It holds SQL, and `OpenTibbStack\Core\Database` is the one directory
 * `skeleton/phpstan-disallowed.neon` allows raw SQL in, which is also the
 * namespace `AGENTS.md` rule 21 names.
 *
 * ## How it stays inside rule 21
 *
 * Nothing is concatenated into any of the three statements — not an
 * identifier, not an operator's configuration, not a value. That is stricter
 * than the provisioner, which has no choice: `CREATE DATABASE` takes an
 * identifier and MySQL never binds one. A read needs none of that.
 *
 *  - the schema listing takes no parameter at all and has no `WHERE`;
 *  - the table listing and the account listing each take one **bound** `LIKE`
 *    pattern. The pattern is a value, built by {@see self::likeFor()} with its
 *    `LIKE` metacharacters escaped, and travels as a binding;
 *  - no statement names a table OTS owns, so no statement-policy bypass is
 *    needed or taken. All three are plain `SELECT`s, which `StatementPolicy`
 *    permits on a guarded connection.
 *
 * ## The provisioning connection, not the landlord one
 *
 * `information_schema.schemata` lists only the schemas the connected account
 * holds some privilege on. In production the landlord credential reaches the
 * landlord database alone (decision 0002), so every tenant schema would be
 * invisible and every tenant would look like a leftover. The provisioning
 * account is the one with privileges on the `ots_t_%` pattern, so it is the one
 * that can see them, and its fail-closed refusal outside `local` and `testing`
 * is inherited unchanged from `ProvisioningConnection`.
 *
 * ## The account read needs a grant the other two do not
 *
 * `mysql.user` is readable only by an account holding `SELECT` on it.
 * `skeleton/README.md` carries the grant — two non-secret columns, `User` and
 * `Host`, never `authentication_string` — and {@see self::accounts()} lets the
 * refusal through to the caller rather than swallowing it, because a caller
 * that cannot tell "no accounts" from "not allowed to look" would report a
 * clean server.
 *
 * Internal (decision 0014 section 3), and not sealed, for the same reason
 * `TenantDatabaseProvisioner` is not: a test substitutes it through the
 * container to prove the refusal paths — a schema read the account is not
 * allowed to make, and a `mysql.user` read without the grant — neither of which
 * can be provoked from MySQL without taking privileges away from the
 * developer's own account. There is no test-only branch in this class.
 */
class TenantObjectInventory
{
    /**
     * @param  Closure(): DatabaseManager  $databaseManager  Resolved on use rather
     *                                                       than held, for the
     *                                                       reason
     *                                                       `ProvisioningConnection`
     *                                                       gives.
     */
    public function __construct(
        private readonly Closure $databaseManager,
        private readonly ProvisioningConnection $connection,
    ) {}

    /**
     * A `LIKE` pattern matching everything beginning with one prefix and ending
     * with one suffix.
     *
     * The `LIKE` metacharacters are escaped, which is load bearing for exactly
     * the reason the `GRANT` pattern in `TenantDatabaseProvisioner` is: in a
     * `LIKE` an unescaped `_` is a single-character wildcard, so the unescaped
     * form of `ots_t_` would also match `otsXtY`. Widening a read is not
     * dangerous the way widening a grant is, but a pattern that matches more
     * than OTS owns would pull names that are nobody's business into memory.
     *
     * Escaped with a backslash, which is MySQL's default `LIKE` escape
     * character, and the result is a bound value in every caller.
     */
    public static function likeFor(string $prefix, string $suffix): string
    {
        return self::escapeLike($prefix).'%'.self::escapeLike($suffix);
    }

    /**
     * Every schema on the server the connected account can see, unfiltered.
     *
     * No `WHERE` and no binding: the caller filters by the tenant naming
     * convention, which is the one thing that decides whether a schema is OTS's
     * (see `TenantNames::matches()`). Filtering in PHP rather than in SQL keeps
     * this statement a constant string with no pattern in it at all, and the
     * row count is the number of schemas on one server.
     *
     * Names that are not OTS's are read into memory for as long as it takes the
     * caller to drop them, and are never printed, logged or counted.
     *
     * @return list<string>
     */
    public function schemas(): array
    {
        $names = [];

        foreach ($this->connection()->select('select schema_name as name from information_schema.schemata') as $row) {
            $name = is_object($row) ? ($row->name ?? null) : null;

            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The tables of every schema matching one `LIKE` pattern, keyed by schema.
     *
     * One statement for the whole server rather than one per tenant. A platform
     * with hundreds of tenants would otherwise issue hundreds of round trips to
     * answer one question, and `information_schema.tables` can answer it once.
     * A schema with no tables does not appear in the result at all, which is
     * why the caller works from its own list of schemas and treats a missing
     * key as "no tables" rather than reading this as the set of schemas.
     *
     * @param  string  $like  A pattern from {@see self::likeFor()}. Bound.
     * @return array<string, list<string>>
     */
    public function tablesBySchema(string $like): array
    {
        $tables = [];

        $rows = $this->connection()->select(
            'select table_schema as schema_name, table_name as table_name '
            .'from information_schema.tables where table_schema like ?',
            [$like],
        );

        foreach ($rows as $row) {
            $schema = is_object($row) ? ($row->schema_name ?? null) : null;
            $table = is_object($row) ? ($row->table_name ?? null) : null;

            if (is_string($schema) && is_string($table)) {
                $tables[$schema][] = $table;
            }
        }

        return $tables;
    }

    /**
     * The MySQL accounts matching one `LIKE` pattern, as a count of hosts per
     * account name.
     *
     * Hosts are counted rather than returned, because the caller reports an
     * account by name: a tenant row records `db_username` and no host, the host
     * being operator configuration (`OTS_TENANT_DB_USER_HOST`). The count is
     * what lets the caller say that one name exists at more than one host,
     * which is a thing an operator wants to know and cannot see from the row.
     *
     * Two columns are read, `User` and `Host`. Neither is a secret. Nothing on
     * this path reads `authentication_string` or any other column of
     * `mysql.user` (`AGENTS.md` rule 12).
     *
     * A `QueryException` from a missing `SELECT` privilege is **not** caught
     * here. See the class docblock.
     *
     * @param  string  $like  A pattern from {@see self::likeFor()}. Bound.
     * @return array<string, int> Host count, keyed by account name.
     */
    public function accounts(string $like): array
    {
        $accounts = [];

        $rows = $this->connection()->select(
            'select user as account, host as host from mysql.user where user like ?',
            [$like],
        );

        foreach ($rows as $row) {
            $account = is_object($row) ? ($row->account ?? null) : null;
            $host = is_object($row) ? ($row->host ?? null) : null;

            if (is_string($account) && is_string($host)) {
                $accounts[$account] = ($accounts[$account] ?? 0) + 1;
            }
        }

        return $accounts;
    }

    /**
     * The provisioning connection, prepared on first use.
     */
    private function connection(): Connection
    {
        return ($this->databaseManager)()->connection($this->connection->prepare());
    }

    /**
     * Escape the three characters that mean something to `LIKE`.
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}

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
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * The only code that creates a tenant's database, its MySQL account and that
 * account's grants (Phase 1 deliverable 4, task T6).
 *
 * It lives in `OpenTibbStack\Core\Database` because that is the one place the
 * static analysis allows `Connection::statement()`: everything here is a
 * statement no query builder can express. `CREATE DATABASE`, `CREATE USER`,
 * `GRANT`, `DROP USER` and `DROP TABLE` are not row operations and have no
 * builder, and a database name, an account name and a host are identifiers,
 * which MySQL never accepts as bound parameters.
 *
 * ## How that stays inside AGENTS.md rule 21
 *
 * Rule 21 bans SQL built by string concatenation. What is concatenated here is
 * never a value, and the one part of it that does come from an operator is
 * validated against a character class that cannot carry syntax:
 *
 *  - a database and account name is built by `TenantNames` from the tenant's
 *    integer primary key and a constant prefix, and is re-checked here against
 *    `[a-z0-9_]+` before it is quoted;
 *  - the account host is operator configuration, from
 *    `OTS_TENANT_DB_USER_HOST`. `TenantAccountHost` is the only way to hold one
 *    and it refuses anything but `/\A[A-Za-z0-9._%:\/-]{1,255}\z/D`: letters,
 *    digits, the dot, hyphen and underscore, the two MySQL wildcards, and the
 *    colon and slash an IPv6 address with a netmask needs. No single quote, no
 *    double quote, no backtick, no backslash, no whitespace, no semicolon and no
 *    comment sequence, so the value cannot end the literal it sits in or start
 *    anything after it. It is validated once, where it is read from
 *    configuration, and cannot reach this class by any other route;
 *  - the one value in any of these statements, the generated password, is
 *    64 hexadecimal characters by construction and re-checks itself before it
 *    is interpolated — see `TenantDatabaseCredential`, which also explains why
 *    it cannot be bound;
 *  - the one genuine parameter anywhere on this path, the database name in the
 *    `information_schema` lookups, **is** bound.
 *
 * Every identifier is backtick-quoted, and in a `GRANT` the underscores of the
 * database pattern are escaped. That escaping is load bearing: the database
 * argument of `GRANT` is a pattern, so unescaped, `ots_t_5` would also cover
 * `otsXtY5` and is a wider grant than the provisioning account is allowed to
 * hand out. MySQL refuses it with "Access denied ... to database".
 *
 * ## What the tenant account gets
 *
 * Exactly {@see self::TENANT_PRIVILEGES}, on its own database and nowhere else.
 * No `GRANT OPTION`, no `CREATE USER`, nothing on `*.*`, no `FILE`, no stored
 * programs, no `LOCK TABLES`. That is decision 0003's "its own MySQL user, which
 * can reach only that tenant's database", and the negative half of it is proved
 * by a test that connects as one tenant against another's database.
 *
 * ## Not idempotent, on purpose
 *
 * No `IF NOT EXISTS` and no `ALTER USER`. The test harness from task T5b uses
 * both, and it is right to: it rebuilds the same two throwaway databases on
 * every run. Here they would be dangerous. A database that already exists is
 * either another tenant's data or an orphan from a failed creation, and
 * adopting it silently would point a new practice at it; an account that
 * already exists is a live credential, and `ALTER USER` would change the
 * password of whatever is using it. Both are refusals instead.
 *
 * ## Not final
 *
 * Internal (decision 0014 section 3), and not sealed: the failure tests
 * substitute one step through the container to prove the rollback path for a
 * grant that fails, which cannot be provoked from MySQL without taking
 * privileges away from the developer's own account. There is no test-only
 * branch anywhere in this class.
 */
class TenantDatabaseProvisioner
{
    /**
     * The privileges a tenant's own account holds on its own database.
     *
     * `SELECT`, `INSERT`, `UPDATE` and `DELETE` are the application;
     * `CREATE`, `DROP`, `ALTER`, `INDEX` and `REFERENCES` are what the tenant
     * migrations need, including a rollback and a foreign key.
     *
     * Phase 4 revisits this. The per-tenant audit table has to be unwritable by
     * the account the application uses (decision 0007), and an account with
     * `UPDATE` and `DELETE` on its whole database cannot satisfy that.
     *
     * @var list<string>
     */
    public const array TENANT_PRIVILEGES = [
        'SELECT',
        'INSERT',
        'UPDATE',
        'DELETE',
        'CREATE',
        'DROP',
        'ALTER',
        'INDEX',
        'REFERENCES',
    ];

    /**
     * What an identifier this class will quote may hold.
     *
     * Tighter than MySQL allows, and tighter than `TenantConnection` enforces,
     * because these names are built by OTS rather than accepted from anywhere.
     */
    private const string IDENTIFIER_PATTERN = '/\A[a-z0-9_]{1,64}\z/D';

    /**
     * @param  Closure(): DatabaseManager  $databaseManager
     */
    public function __construct(
        private readonly Closure $databaseManager,
        private readonly ProvisioningConnection $connection,
        private readonly TenantAccountHost $host,
        private readonly string $environment,
    ) {}

    /**
     * Refuse a database name that is already taken on this server.
     *
     * Run before `CREATE DATABASE` so that the refusal names the clash and says
     * what it means, rather than arriving as "database exists" from the driver.
     * A name can be taken by an orphan from a failed creation, or by a landlord
     * database restored from a backup whose auto-increment has fallen behind
     * the server's databases.
     *
     * @throws RuntimeException
     */
    public function assertDatabaseIsFree(string $database): void
    {
        $this->assertIdentifier($database, 'database name');

        $existing = $this->connection()->select(
            'select schema_name from information_schema.schemata where schema_name = ?',
            [$database],
        );

        if ($existing !== []) {
            throw new RuntimeException(sprintf(
                'Database [%s] already exists on this server. A tenant is never pointed at a database that is '
                .'already there: it is either another tenant\'s data or an orphan from a failed creation. '
                .'Nothing was created.',
                $database,
            ));
        }
    }

    public function createDatabase(string $database): void
    {
        $this->assertIdentifier($database, 'database name');

        // Character set and collation are the ones config/database.php ships
        // for both the landlord and the tenant connection. They are literals
        // here rather than read from configuration because a tenant database
        // created in another encoding would be unreadable by the connection
        // that has to use it.
        $this->connection()->statement(sprintf(
            'CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            self::quoteIdentifier($database),
        ));
    }

    /**
     * Create the tenant's own MySQL account.
     *
     * The only statement in OTS that carries a credential in its text. A
     * failure is caught and re-thrown carrying the driver's own reason from the
     * `PDOException` underneath, never the `QueryException` message: Laravel
     * appends the statement to that, and this statement is the password
     * (AGENTS.md rules 11 and 12).
     */
    public function createAccount(string $account, TenantDatabaseCredential $credential): void
    {
        $this->assertIdentifier($account, 'account name');
        $credential->assertSafeToInterpolate();

        $statement = sprintf(
            'CREATE USER %s IDENTIFIED BY %s',
            $this->quoteAccount($account),
            "'".$credential->reveal()."'",
        );

        try {
            $this->connection()->statement($statement);
        } catch (QueryException $exception) {
            throw new RuntimeException(sprintf(
                'Could not create the MySQL account [%s] for a new tenant. MySQL said: %s',
                $account,
                self::reason($exception),
            ), previous: $exception->getPrevious());
        }
    }

    /**
     * Grant the tenant's account its privileges, on its own database only.
     */
    public function grantOnDatabase(string $database, string $account): void
    {
        $this->assertIdentifier($database, 'database name');
        $this->assertIdentifier($account, 'account name');

        $this->connection()->statement(sprintf(
            'GRANT %s ON %s.* TO %s',
            implode(', ', self::TENANT_PRIVILEGES),
            self::quoteGrantPattern($database),
            $this->quoteAccount($account),
        ));
    }

    /**
     * Remove an account again, for the rollback of a half-made tenant.
     *
     * `IF EXISTS`, because this runs on a path where it is not known how far
     * the creation got.
     */
    public function dropAccount(string $account): void
    {
        $this->assertIdentifier($account, 'account name');

        $this->connection()->statement(sprintf(
            'DROP USER IF EXISTS %s',
            $this->quoteAccount($account),
        ));
    }

    /**
     * Empty a tenant database again, for the rollback of a half-migrated
     * tenant.
     *
     * The database itself stays. `DROP DATABASE` is refused on every guarded
     * connection under every bypass purpose but the test harness's teardown of
     * a throwaway `_testing` database (task T9b), because no per-table rule can
     * see which tables a dropped database destroys (task T-A1), so a failed
     * creation in a real deployment leaves an empty database behind and the
     * orphan detector (task T6a) reports it.
     *
     * Runs on the provisioning connection rather than as the tenant's own
     * account, so it does not depend on a tenant being current or on the
     * account still existing.
     *
     * From Phase 4 this will refuse to drop a per-tenant audit table, because
     * that table will be registered as protected. That is correct: an audit row
     * is never destroyed to tidy up a failed creation.
     *
     * @return list<string> The tables that were dropped.
     */
    public function dropAllTables(string $database): array
    {
        $this->assertIdentifier($database, 'database name');

        $rows = $this->connection()->select(
            'select table_name as name from information_schema.tables where table_schema = ? order by table_name',
            [$database],
        );

        $dropped = [];

        foreach ($rows as $row) {
            $table = is_object($row) ? ($row->name ?? null) : null;

            if (! is_string($table) || preg_match(self::IDENTIFIER_PATTERN, $table) !== 1) {
                // A table this class cannot name safely is left in place. The
                // orphan detector reports what is left behind; guessing at
                // quoting here would be the one place a name nobody built
                // reached a statement.
                continue;
            }

            $this->connection()->statement(sprintf(
                'DROP TABLE IF EXISTS %s.%s',
                self::quoteIdentifier($database),
                self::quoteIdentifier($table),
            ));

            $dropped[] = $table;
        }

        return $dropped;
    }

    /**
     * The provisioning connection, prepared on first use.
     */
    private function connection(): Connection
    {
        return ($this->databaseManager)()->connection($this->connection->prepare());
    }

    /**
     * @throws RuntimeException
     */
    private function assertIdentifier(string $value, string $what): void
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $value) !== 1) {
            throw new RuntimeException(sprintf(
                'A tenant %s must be lowercase letters, digits and underscores, at most 64 characters. '
                .'Provisioning refuses anything else, because an identifier travels in the statement text and '
                .'cannot be bound (AGENTS.md rule 21).',
                $what,
            ));
        }

        if ($this->environment === 'testing' && ! str_ends_with($value, '_testing')) {
            // The same guard the landlord and tenant test harnesses carry. A
            // test run provisions for real, and the suffix is what authorises
            // the teardown that drops the database again (task T9b), so a
            // database a test creates has to be recognisable as throwaway.
            throw new RuntimeException(sprintf(
                'Refusing to provision %s [%s] in the testing environment: it does not end in _testing. Set '
                .'[%s] so a test\'s database and account are recognisable as throwaway.',
                $what,
                $value,
                'OTS_TENANT_DATABASE_SUFFIX',
            ));
        }
    }

    private static function quoteIdentifier(string $value): string
    {
        return '`'.$value.'`';
    }

    /**
     * A database name as the `GRANT` statement's database *pattern*: quoted,
     * with the underscores escaped so they are underscores and not wildcards.
     */
    private static function quoteGrantPattern(string $database): string
    {
        return '`'.str_replace('_', '\\_', $database).'`';
    }

    private function quoteAccount(string $account): string
    {
        return "'".$account."'@'".$this->host->value."'";
    }

    /**
     * The driver's reason for a failure, read from the `PDOException`
     * underneath rather than from the `QueryException`.
     *
     * Laravel appends the statement and its bindings to its own message, and
     * one statement on this path carries a credential. The PDO message carries
     * the reason and no SQL.
     */
    private static function reason(QueryException $exception): string
    {
        return $exception->getPrevious()?->getMessage() ?? 'no reason reported by the driver';
    }
}

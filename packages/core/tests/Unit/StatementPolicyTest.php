<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Database\BypassKey;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Database\StatementRule;
use OpenTibbStack\Core\Enums\BypassPurpose;
use OpenTibbStack\Core\Enums\StatementVerb;
use OpenTibbStack\Core\Exceptions\StatementRefused;

/*
 * The append-only rule, decided (AGENTS.md rule 20, task T-A1).
 *
 * This file is the specification of what a protected table accepts. The
 * statement policy is the application-layer half of keeping the audit log
 * append-only; the database-level half, a MySQL user with no UPDATE or DELETE
 * grant on the audit tables, arrives with the key and audit work in Phases 3
 * and 4. Neither replaces the other.
 *
 * No database is involved: the policy decides from the statement text, so every
 * case here is a string and an expectation.
 */

/**
 * A policy protecting one table, with no bypass in force.
 */
function auditPolicy(string $environment = 'testing'): StatementPolicy
{
    $policy = new StatementPolicy(static fn (): string => $environment);
    $policy->protect(StatementRule::appendOnly('landlord_audit'));

    return $policy;
}

// --- What a protected table accepts -----------------------------------------

it('lets a plain read and a plain append through', function (string $sql): void {
    auditPolicy()->guard('landlord', $sql);
})->with([
    'select' => ['select * from landlord_audit where id = ?'],
    'select backticked' => ['select * from `landlord_audit` order by id desc'],
    'select counting' => ['select count(*) as total from landlord_audit'],
    'select joined' => ['select a.id from landlord_audit as a inner join tenants as t on t.id = a.tenant_id'],
    'insert' => ['insert into `landlord_audit` (`action`, `actor_label`) values (?, ?)'],
    'insert ignore' => ['insert ignore into landlord_audit (action) values (?)'],
    'insert from select' => ['insert into landlord_audit (action) select action from landlord_audit_archive'],
    'trailing semicolon' => ['select * from landlord_audit;'],
])->throwsNoExceptions();

it('ignores a statement that names no protected table', function (string $sql): void {
    auditPolicy()->guard('landlord', $sql);
})->with([
    'update elsewhere' => ['update tenants set name = ? where id = ?'],
    'delete elsewhere' => ['delete from tenants where id = ?'],
    'truncate elsewhere' => ['truncate table sessions'],
    'drop table elsewhere' => ['drop table if exists probe'],
    'the table name only inside quoted data' => ["insert into notes (body) values ('delete from landlord_audit')"],
    'a semicolon only inside quoted data' => ["insert into notes (body) values ('a; b')"],
    'a column spelling a keyword' => ['select `update` from tenants'],
])->throwsNoExceptions();

// --- What it refuses --------------------------------------------------------

it('refuses anything that could change a row that is already there', function (string $sql): void {
    auditPolicy()->guard('landlord', $sql);
})->with([
    'update' => ['update landlord_audit set action = ? where id = ?'],
    'delete' => ['delete from landlord_audit where id = ?'],
    'delete everything' => ['delete from landlord_audit'],
    'replace' => ['replace into landlord_audit (id, action) values (?, ?)'],
    'truncate' => ['truncate table landlord_audit'],
    'truncate without table' => ['truncate landlord_audit'],
    'drop table' => ['drop table landlord_audit'],
    'drop table if exists' => ['drop table if exists `landlord_audit`'],
    'alter' => ['alter table landlord_audit drop column action'],
    'rename' => ['rename table landlord_audit to landlord_audit_old'],
    'upsert' => ['insert into landlord_audit (id, action) values (?, ?) on duplicate key update action = ?'],
    'cte then delete' => ['with x as (select id from tenants) delete from landlord_audit where tenant_id in (select id from x)'],
    'cte then update' => ['with x as (select id from tenants) update landlord_audit set action = ?'],
    'two statements' => ['select 1; delete from landlord_audit'],
    'two statements, the protected one first' => ['select * from landlord_audit; drop table tenants'],
    'comment inside the keywords' => ['delete/* nothing to see */from landlord_audit'],
    'line comment before the statement' => ["-- fixing a typo\ndelete from landlord_audit"],
    'executable comment' => ['/*!40101 delete from landlord_audit */'],
    'schema qualified' => ['delete from `ots_landlord`.`landlord_audit`'],
    'mixed case' => ['DeLeTe FROM LandLord_Audit'],
    'locking read' => ['select * from landlord_audit where id = ? for update'],
    'shared locking read' => ['select * from landlord_audit where id = ? for share'],
    'old shared locking read' => ['select * from landlord_audit lock in share mode'],
    'export to a file' => ["select * from landlord_audit into outfile '/tmp/audit.csv'"],
    'import from a file' => ["load data infile '/tmp/audit.csv' into table landlord_audit"],
    'grant' => ['grant update on landlord_audit to ?'],
    'a verb nobody has named' => ['handler landlord_audit open'],
])->throws(StatementRefused::class);

it('refuses a statement that hides the table it touches, whatever it names', function (string $sql): void {
    // Dynamic SQL and stored programs carry their tables in a string the policy
    // never reads, so there is no per-table rule that could see them coming.
    // Laravel uses PDO prepared statements and needs none of these.
    auditPolicy()->guard('landlord', $sql);
})->with([
    'prepare' => ["prepare s from 'delete from landlord_audit'"],
    'prepare naming nothing protected' => ["prepare s from 'select 1'"],
    'execute' => ['execute s'],
    'deallocate' => ['deallocate prepare s'],
    'call' => ['call clean_up()'],
])->throws(StatementRefused::class);

it('refuses dropping a database or a schema', function (string $sql): void {
    // Neither statement names a table, so every protected table in that
    // database would go with it unseen. Creating and dropping a tenant database
    // belongs to the tenant lifecycle (task T6), which gets its own purpose and
    // a check on the database name.
    auditPolicy()->guard('landlord', $sql);
})->with([
    'drop database' => ['drop database ots_tenant_1'],
    'drop database if exists' => ['drop database if exists `ots_tenant_1`'],
    'drop schema' => ['drop schema ots_tenant_1'],
    'reflowed' => ["drop\n  database ots_tenant_1"],
    'through an executable comment' => ['drop /*!40101 database */ ots_tenant_1'],
])->throws(StatementRefused::class);

it('refuses a write to a protected table on any connection', function (string $connection): void {
    auditPolicy()->guard($connection, 'delete from landlord_audit');
})->with(['landlord', 'tenant', 'anything-else'])->throws(StatementRefused::class);

// --- What the refusal says --------------------------------------------------

it('names the connection, the table and the verb, and never the statement', function (): void {
    // Rule 11: an exception message reaches logs and error pages, and a refused
    // statement's literals can hold personal or clinical data.
    $refusal = null;

    try {
        auditPolicy()->guard('landlord', "update landlord_audit set actor_label = 'Sibongile Dlamini'");
    } catch (StatementRefused $caught) {
        $refusal = $caught;
    }

    expect($refusal)->toBeInstanceOf(StatementRefused::class)
        ->and($refusal?->connection)->toBe('landlord')
        ->and($refusal?->table)->toBe('landlord_audit')
        ->and($refusal?->verb)->toBe(StatementVerb::Update)
        ->and($refusal?->getMessage())->not->toContain('Sibongile')
        ->and($refusal?->getMessage())->not->toContain('actor_label')
        ->and($refusal?->sanitizedStatement())->not->toContain('Sibongile')
        ->and($refusal?->sanitizedStatement())->toContain('?');
});

it('names no table when the statement named none', function (): void {
    $refusal = null;

    try {
        auditPolicy()->guard('landlord', 'drop database ots_tenant_1');
    } catch (StatementRefused $caught) {
        $refusal = $caught;
    }

    expect($refusal?->table)->toBeNull()
        ->and($refusal?->verb)->toBe(StatementVerb::Drop);
});

// --- Bypasses ---------------------------------------------------------------

it('lets a migration do the schema work it has to do', function (string $sql): void {
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forLandlordMigrations(), static function () use ($policy, $sql): void {
        $policy->guard('landlord', $sql);
    });
})->with([
    'create' => ['create table `landlord_audit` (`id` bigint unsigned not null auto_increment primary key)'],
    'create with referential actions' => [
        'create table `landlord_audit` (`tenant_id` bigint unsigned null, `at` timestamp on update '
        .'current_timestamp, constraint `fk` foreign key (`tenant_id`) references `tenants` (`id`) on delete '
        .'set null)',
    ],
    'alter' => ['alter table `landlord_audit` add column `reason` text null'],
    'rename' => ['rename table `landlord_audit` to `landlord_audit_v2`'],
    'drop' => ['drop table if exists `landlord_audit`'],
    'insert' => ['insert into `landlord_audit` (`action`) values (?)'],
])->throwsNoExceptions();

it('still refuses a migration that would change or remove an entry', function (string $sql): void {
    // The ceiling over every purpose. A bypass widens which verbs a protected
    // table accepts; it is never an off-switch.
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forLandlordMigrations(), static function () use ($policy, $sql): void {
        $policy->guard('landlord', $sql);
    });
})->with([
    'update' => ['update `landlord_audit` set `action` = ?'],
    'backfilling update' => ['update `landlord_audit` set `reason` = ? where `reason` is null'],
    'delete' => ['delete from `landlord_audit` where `id` < ?'],
    'replace' => ['replace into `landlord_audit` (`id`) values (?)'],
    'truncate' => ['truncate table `landlord_audit`'],
    'cte then update' => ['with x as (select 1) update `landlord_audit` set `action` = ?'],
    'upsert' => ['insert into `landlord_audit` (`id`) values (?) on duplicate key update `id` = `id`'],
    'two statements' => ['drop table `landlord_audit`; select 1'],
    'drop database' => ['drop database `ots_landlord`'],
])->throws(StatementRefused::class);

it('gives the test harness the one verb it needs and nothing else', function (): void {
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forTestDatabaseRefresh(), static function () use ($policy): void {
        $policy->guard('landlord', 'drop table `landlord_audit`');
    });

    $alter = static function () use ($policy): void {
        $policy->bypass(BypassKey::forTestDatabaseRefresh(), static function () use ($policy): void {
            $policy->guard('landlord', 'alter table `landlord_audit` add column `x` int null');
        });
    };

    expect($alter)->toThrow(StatementRefused::class);
});

// --- Dropping a throwaway tenant database (task T9b) ------------------------

/*
 * The one `DROP DATABASE` the policy lets through. Four conditions have to
 * hold: the purpose, the testing environment, no second statement, and the
 * whole statement being the one shape. These cases are the specification of
 * that shape; the statement the test harness actually sends is proved to match
 * it against a real connection in
 * skeleton/tests/Feature/TestTenantDatabaseTeardownTest.php.
 */

it('lets the test harness drop a throwaway tenant database', function (string $sql): void {
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forTestTenantDatabaseTeardown(), static function () use ($policy, $sql): void {
        $policy->guard('provisioning', $sql);
    });
})->with([
    'the statement the harness sends' => ['DROP DATABASE IF EXISTS `ots_t_1_testing`'],
    'a nine-digit id' => ['DROP DATABASE IF EXISTS `ots_t_999999999_testing`'],
])->throwsNoExceptions();

it('refuses to drop a database when the purpose is not the teardown purpose', function (?BypassKey $key): void {
    $policy = auditPolicy();
    $sql = 'DROP DATABASE IF EXISTS `ots_t_1_testing`';

    if ($key === null) {
        $policy->guard('provisioning', $sql);

        return;
    }

    $policy->bypass($key, static function () use ($policy, $sql): void {
        $policy->guard('provisioning', $sql);
    });
})->with([
    'no bypass at all' => [null],
    'landlord migrations' => [BypassKey::forLandlordMigrations()],
    'test database refresh' => [BypassKey::forTestDatabaseRefresh()],
])->throws(StatementRefused::class);

it('refuses to drop a database outside the testing environment', function (string $environment): void {
    // The environment check is first, so this is refused whatever the name is.
    $policy = auditPolicy($environment);

    $policy->bypass(BypassKey::forTestTenantDatabaseTeardown(), static function () use ($policy): void {
        $policy->guard('provisioning', 'DROP DATABASE IF EXISTS `ots_t_1_testing`');
    });
})->with(['local', 'staging', 'production'])->throws(StatementRefused::class);

it('refuses every statement shape but the one, even under the teardown purpose', function (string $sql): void {
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forTestTenantDatabaseTeardown(), static function () use ($policy, $sql): void {
        $policy->guard('provisioning', $sql);
    });
})->with([
    // Names that are not a throwaway tenant database.
    'the landlord database' => ['DROP DATABASE IF EXISTS `ots_landlord`'],
    'the landlord test database' => ['DROP DATABASE IF EXISTS `ots_testing`'],
    'a production tenant database' => ['DROP DATABASE IF EXISTS `ots_t_1`'],
    'a non-numeric id' => ['DROP DATABASE IF EXISTS `ots_t_abc_testing`'],
    'a suffixed name' => ['DROP DATABASE IF EXISTS `ots_t_1_testing_x`'],
    'a prefixed name' => ['DROP DATABASE IF EXISTS `x_ots_t_1_testing`'],
    'no id at all' => ['DROP DATABASE IF EXISTS `ots_t__testing`'],
    'the mysql database' => ['DROP DATABASE IF EXISTS `mysql`'],
    // A trailing newline inside the identifier. A `$` anchor would accept this;
    // `\z` with the D modifier does not.
    'a newline inside the name' => ["DROP DATABASE IF EXISTS `ots_t_1_testing\n`"],
    // Nothing is trimmed, so whitespace around the statement means the
    // statement was not built by the one class allowed to send it.
    'a trailing newline' => ["DROP DATABASE IF EXISTS `ots_t_1_testing`\n"],
    'indented' => ['  DROP DATABASE IF EXISTS `ots_t_1_testing`'],
    'a trailing space' => ['DROP DATABASE IF EXISTS `ots_t_1_testing` '],
    'double-spaced' => ['DROP  DATABASE IF EXISTS `ots_t_1_testing`'],
    // Statement shapes.
    'a second statement' => ['DROP DATABASE IF EXISTS `ots_t_1_testing`; DROP DATABASE `ots_landlord`'],
    'a second statement on the next line' => ["DROP DATABASE IF EXISTS `ots_t_1_testing`;\nselect 1"],
    'two names' => ['DROP DATABASE IF EXISTS `ots_t_1_testing`, `ots_landlord`'],
    'no IF EXISTS' => ['DROP DATABASE `ots_t_1_testing`'],
    'unquoted' => ['DROP DATABASE IF EXISTS ots_t_1_testing'],
    'single-quoted' => ["DROP DATABASE IF EXISTS 'ots_t_1_testing'"],
    'lowercase' => ['drop database if exists `ots_t_1_testing`'],
    'reflowed' => ["DROP\n  DATABASE IF EXISTS `ots_t_1_testing`"],
    'with a comment' => ['DROP DATABASE IF EXISTS `ots_t_1_testing` -- tidy up'],
    'with a trailing clause' => ['DROP DATABASE IF EXISTS `ots_t_1_testing` cascade'],
    'through an executable comment' => ['DROP /*!40101 DATABASE */ IF EXISTS `ots_t_1_testing`'],
    // A schema is a database by another name, and stays refused under every
    // purpose.
    'drop schema' => ['DROP SCHEMA IF EXISTS `ots_t_1_testing`'],
])->throws(StatementRefused::class);

it('gives the teardown purpose no verbs on a protected table at all', function (): void {
    // The statement it exists for names no table, so it widens nothing here —
    // not even DROP, which would make the audit table droppable while the
    // window is open.
    expect(BypassPurpose::TestTenantDatabaseTeardown->allowedVerbs())->toBe([]);
});

it('still refuses a write to a protected table under the teardown purpose', function (string $sql): void {
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forTestTenantDatabaseTeardown(), static function () use ($policy, $sql): void {
        $policy->guard('landlord', $sql);
    });
})->with([
    'update' => ['update `landlord_audit` set `action` = ?'],
    'delete' => ['delete from `landlord_audit` where `id` < ?'],
    'truncate' => ['truncate table `landlord_audit`'],
    // DROP is the purpose's one verb, but it is the verb for a database, not a
    // licence to drop the audit table.
    'drop the audit table' => ['drop table `landlord_audit`'],
])->throws(StatementRefused::class);

it('leaves the drop refused again once the teardown bypass has ended', function (): void {
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forTestTenantDatabaseTeardown(), static function () use ($policy): void {
        $policy->guard('provisioning', 'DROP DATABASE IF EXISTS `ots_t_1_testing`');
    });

    $afterwards = static function () use ($policy): void {
        $policy->guard('provisioning', 'DROP DATABASE IF EXISTS `ots_t_1_testing`');
    };

    expect($afterwards)->toThrow(StatementRefused::class);
});

it('puts the policy back after a bypass, including when the operation throws', function (): void {
    $policy = auditPolicy();

    try {
        $policy->bypass(BypassKey::forLandlordMigrations(), static function (): void {
            throw new RuntimeException('the migration failed');
        });
    } catch (RuntimeException) {
        // The point of the test is what is left behind, not the throw.
    }

    $drop = static function () use ($policy): void {
        $policy->guard('landlord', 'drop table `landlord_audit`');
    };

    expect($drop)->toThrow(StatementRefused::class);
});

it('restores the outer purpose when a bypass is nested inside another', function (): void {
    $policy = auditPolicy();

    $policy->bypass(BypassKey::forLandlordMigrations(), static function () use ($policy): void {
        $policy->bypass(BypassKey::forTestDatabaseRefresh(), static function () use ($policy): void {
            // The inner purpose is in force here, and it has no ALTER.
            $alter = static function () use ($policy): void {
                $policy->guard('landlord', 'alter table `landlord_audit` add `x` int null');
            };

            expect($alter)->toThrow(StatementRefused::class);
        });

        // Back under the outer purpose, which has.
        $policy->guard('landlord', 'alter table `landlord_audit` add `x` int null');
    });
});

// --- The registry -----------------------------------------------------------

it('registers a table once however many times it is protected', function (): void {
    $policy = auditPolicy();
    $policy->protect(StatementRule::appendOnly('LANDLORD_AUDIT'));

    expect($policy->rules())->toHaveCount(1);
});

it('clears the registry only in a test environment', function (): void {
    $testing = auditPolicy();
    $testing->reset();

    expect($testing->rules())->toBe([]);

    $production = auditPolicy('production');

    $reset = static function () use ($production): void {
        $production->reset();
    };

    expect($reset)->toThrow(RuntimeException::class, 'the environment is [production], not testing');
});

// --- The fast path ----------------------------------------------------------

it('reads a statement in full only when there is something in it to find', function (): void {
    $policy = auditPolicy();

    $policy->guard('landlord', 'select * from tenants where subdomain = ?');
    $policy->guard('landlord', 'insert into sessions (id, payload) values (?, ?)');
    $policy->guard('landlord', 'update tenants set state = ? where id = ?');

    expect($policy->scans())->toBe(0);

    $policy->guard('landlord', 'select * from landlord_audit');

    expect($policy->scans())->toBe(1);

    // A statement with no protected table in it still has to be read when it
    // carries one of the keywords the connection-level checks are about.
    $policy->guard('landlord', 'drop table probe');

    expect($policy->scans())->toBe(2);
});

# OTS skeleton — local development guide

This directory is the thin OpenTibbStack application: a Laravel 13 app that consumes
`opentibbstack/core` and `opentibbstack/ui` from `../packages` through Composer path
repositories. Feature code belongs in the packages, not here.

Before you change anything, read [`../AGENTS.md`](../AGENTS.md), the current phase in
[`../MASTERPLAN.md`](../MASTERPLAN.md) and [`../CONTRIBUTING.md`](../CONTRIBUTING.md).

Development data is fake. Never put real patient data in this app, its databases, its
fixtures or its logs.

## Requirements

| Tool | Version | Notes |
| --- | --- | --- |
| PHP | 8.4 | CLI and the web SAPI both on 8.4 |
| Composer | 2.8 or newer | must itself run on PHP 8.4 |
| MySQL | 8.4 LTS | MySQL only, not MariaDB (decision 0001) |
| Node | 22 LTS or newer | needed from Phase 5 for Vite and Tailwind |
| Git | current | with Git Bash on Windows |

PHP extensions: `openssl`, `pdo_mysql`, `mbstring`, `sodium`, `intl`, `bcmath`, `curl`,
`fileinfo`, `zip`, `tokenizer`, `xml`, `ctype`, `dom`, `gd`.

Check all of the above with one command, from the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\check-env.ps1
```

It reports `[OK]`, `[WARN]` and `[FAIL]` per item and exits non-zero if anything failed.
Fix every `[FAIL]` before you go on.

As well as the tools above it checks the three things tenant work depends on: that
`ots.test` and `demo.ots.test` resolve to `127.0.0.1`, that the web server serves
`ots.test` from `skeleton/public` with a `*.ots.test` alias, and that `http://ots.test/`
is answered by this Laravel app. For the web root it scans the Apache and nginx
`sites-enabled` folders for whichever file defines `ots.test`, expanding Apache `Define`
variables, so a site file written as `DocumentRoot "${ROOT}"` is read correctly. Set
`LARAGON_ROOT` if Laragon is not where the script works it out to be.

## Databases

Create two databases and one user before the first setup. The names below are the
defaults the app falls back to — `ots_landlord` and `ots` in `config/database.php`,
`ots_testing` in `phpunit.xml` — so using them means less to configure.

The central connection is called `landlord`, not `mysql`: it reaches the central database
that holds tenants, identities and other shared data (decision 0003). `DB_CONNECTION` in
`.env` is `landlord`.

| Database | Purpose |
| --- | --- |
| `ots_landlord` | the central (landlord) database |
| `ots_testing` | the test database; the guard in `tests/TestCase.php` refuses any database whose name does not end in `_testing` |
| per tenant | created by command in Phase 1, never by hand |

```sql
CREATE DATABASE ots_landlord CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE ots_testing  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'ots'@'127.0.0.1' IDENTIFIED BY 'a-local-development-password';
GRANT ALL PRIVILEGES ON ots_landlord.* TO 'ots'@'127.0.0.1';
GRANT ALL PRIVILEGES ON ots_testing.*  TO 'ots'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Tenant databases get their own restricted MySQL user, created by the tenant-creation
command in Phase 1. Each user can reach only its own tenant database. Do not create
tenant databases or users by hand, and never name a tenant database in application code.

In local development the `ots` user needs two more grants, because Phase 1 creates tenant
databases and tenant MySQL users. These are the grants the test suite is verified against:

```sql
GRANT ALL PRIVILEGES ON `ots\_%`.* TO 'ots'@'127.0.0.1' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'ots'@'127.0.0.1';
FLUSH PRIVILEGES;
```

The first is scoped to database names beginning `ots_`, not `*.*`, and it supersedes the
two per-database grants above. `WITH GRANT OPTION` is needed because each tenant gets its
own MySQL user that must be granted on its own database (decision 0003), so the account
that creates a tenant has to be able to hand out privileges it holds. `CREATE USER` is the
one grant that cannot be scoped to a database pattern, because accounts are not
database-level objects.

**The underscores in `` `ots\_%` `` are escaped, and that matters.** The database argument
of `GRANT` is a pattern, not a name: unescaped, every `_` is a single-character wildcard.
So a grant written `ON ots_tenant_a_testing.*` asks for a pattern that also covers
`otsXtenantYaZtesting`, which is wider than `` `ots\_%` `` and MySQL refuses it with
"Access denied ... to database". `OpenTibbStack\Core\Database\TenantDatabaseProvisioner`
escapes the underscores in the grant it issues for the same reason, and the isolation
harness gives its two test tenants ids that are decimal prefixes of one another so that a
grant one wildcard too wide is caught (see **The tenant isolation harness** below).

The tenant-switch tests (task T5b) and the isolation harness (task T7) need both grants,
and they fail loudly naming the missing privilege rather than skipping — a test that
skipped itself would report tenant isolation as proved when nothing had been proved.

In production the landlord and tenant credentials are separate and far narrower — see
decision 0002. Nothing the application runs with needs `CREATE USER`; the tenant-creation
command runs under its own provisioning credential.

### The provisioning credential

Tenant creation runs on its own connection, `provisioning`, configured from
`DB_PROVISION_*`. **In the `local` and `testing` environments only**, those variables fall
back to the landlord `DB_*` values, which is why a developer machine needs nothing beyond
the two grants above. In any other environment a missing host, database or username is a
refusal naming the variables to set; there is no silent fallback to the credential that
serves web requests.

On a real server the provisioning account needs exactly these, and the database pattern is
`ots\_t\_%` — the tenant databases — rather than the wider `ots\_%`, which also covers the
landlord database:

```sql
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES
  ON `ots\_t\_%`.* TO 'ots_provisioner'@'<app server>' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'ots_provisioner'@'<app server>';
GRANT SELECT (User, Host) ON mysql.user TO 'ots_provisioner'@'<app server>';
```

The third grant is for the orphan detector, `ots:tenant-orphans` (see **Orphan detection**
below), which has to tell a MySQL account left behind by a failed creation from an account
it is not allowed to see. **Without it that command exits 2** and names `--skip-accounts`,
which checks the databases only and reports the account axis as not checked; it never
reports an unchecked axis as clean. The grant is **two columns, `User` and `Host`, neither
of which is a secret** — it is not `SELECT` on `mysql.user` as a whole, so no password hash
and no other column of that table is readable through it (`AGENTS.md` rule 12). On a
development machine the same grant goes to the `ots` account, which is also the provisioning
account there:

```sql
GRANT SELECT (User, Host) ON mysql.user TO 'ots'@'127.0.0.1';
FLUSH PRIVILEGES;
```

**This is a high-privilege credential.** `CREATE USER` carries `DROP USER` and
`ALTER USER`, which on MySQL means it can change or remove any account on the server that
does not hold `SUPER`; `GRANT OPTION` means it can hand out everything it holds. It belongs
to the operator CLI and to later provisioning jobs, and it must never be present in the
web request environment: not in the PHP-FPM pool, not in the web container, not in a `.env`
the web server reads. A platform that provisioned tenants with its request-serving
credential would be answering every request with the privileges above.

Each tenant's own account, which the application does authenticate as, gets far less: the
nine privileges below on its own database and nothing anywhere else. No `GRANT OPTION`, no
`CREATE USER`, nothing on `*.*`, no `FILE`, no stored programs.

```sql
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES
  ON `ots\_t\_<id>`.* TO 'ots_t_<id>'@'<host>';
```

`<host>` comes from `OTS_TENANT_DB_USER_HOST`, which is `%` by default in `local` and
`testing` only. In any other environment it must be set to the app server that reaches the
database server, and a missing value refuses (decision 0002).

## First-time setup

```sh
cd skeleton
composer setup
```

`composer setup` creates `.env` from `.env.example` if it is missing, installs
dependencies, generates the application key, runs the landlord migrations with
`php artisan ots:migrate-landlord`, and installs and builds the front-end assets.

**Use `composer setup`, not a plain `composer install`, on a fresh clone.** The order
matters: `composer install` ends by running `php artisan package:discover`, which boots the
application, and the application refuses to boot without `OTS_CENTRAL_DOMAIN` (see below).
`composer setup` puts `.env` in place first, so the key exists by the time anything boots.
A plain `composer install` on a clone with no `.env` fails at that last step with a message
naming the variable to set; the dependencies are already installed by then, so adding the
value and re-running is enough.

Then set these keys in `skeleton/.env`:

| Key | Local value |
| --- | --- |
| `APP_URL` | `http://ots.test` |
| `OTS_CENTRAL_DOMAIN` | `ots.test` |
| `OTS_CENTRAL_HOSTS` | leave unset |
| `DB_HOST` | `127.0.0.1` |
| `DB_PORT` | `3306` |
| `DB_DATABASE` | `ots_landlord` |
| `DB_USERNAME` | `ots` |
| `DB_PASSWORD` | your local password |
| `DB_TENANT_HOST` | `127.0.0.1` |
| `DB_TENANT_PORT` | `3306` |

`OTS_CENTRAL_DOMAIN` is the domain the tenant subdomains sit under. It has no default and
the application refuses to boot without a usable value: it decides which hosts may hold a
tenant, so a platform running without it would answer every request with the neutral
not-found page and look empty rather than misconfigured. See One host rule below.

`OTS_CENTRAL_HOSTS` is the list of hosts served centrally, comma separated, and it is
deliberately unset locally: unset means the central domain alone, which is what the single
central host was before Phase 2 task T8. Set it when a second central host exists — the
sign-in host of Phase 2, the patient portal of Phase 9 — because a host that is neither
central nor a tenant gets the neutral not-found page. The first entry is canonical: the
passkey relying-party ID and every generated URL sit on it. Each entry is written as a
normalised host, lowercase with no port and no trailing dot, and a host under the central
domain must have a reserved label; anything else refuses to boot.

**Deploying to a server: set `OTS_CENTRAL_DOMAIN` in the real environment before
`composer install` runs.** Not afterwards, and not only in a `.env` written by a later step
of the deployment. `composer install` finishes by running `php artisan package:discover`,
which boots the application and therefore hits the guard, so a deployment that installs
first and configures second fails at the install step. Put it wherever that host keeps its
environment — the systemd unit, the PHP-FPM pool, the container's environment, the shell
profile the deploy runs under — or write `.env` before installing. A real environment
variable wins over `.env`, because Laravel's loader does not overwrite variables that are
already set.

The guard is fail-closed on purpose and is not relaxed for console commands. The same
value is needed by the tenant-iteration helper, the creation command and the queue worker,
not only by HTTP requests, so a build that cannot see it is a build that must not start.

`DB_TENANT_HOST` and `DB_TENANT_PORT` say where the tenant databases live, and that is
all the environment gets to say about a tenant. There is no `DB_TENANT_DATABASE`,
`DB_TENANT_USERNAME` or `DB_TENANT_PASSWORD`: those three are per-tenant and come from
the tenant's own row. See Tenancy below.

### Redis

**A running Redis is required, in every environment and for the full check command.** The
cache, sessions, the queue and the mandatory migration lock all live there (decision 0002,
task T8), and the tests that cover them fail rather than skip when it is missing.

| Variable | Local value |
| --- | --- |
| `REDIS_CLIENT` | `predis` |
| `REDIS_HOST` | `127.0.0.1` |
| `REDIS_PORT` | `6379` |
| `REDIS_PASSWORD` | `null` |
| `REDIS_PREFIX` | `ots-local:` |
| `CACHE_STORE` | `redis` |
| `SESSION_DRIVER` | `redis` |
| `QUEUE_CONNECTION` | `redis` |

`predis` is the client, not the `phpredis` extension: it is pure PHP, so any host that can
run OTS can reach Redis.

`REDIS_PREFIX` has no default and **must be the same on every app server of one platform**.
It is part of the migration lock key, so two app servers that disagree about it do not share
a lock. It used to be derived from `APP_NAME`; that derivation is gone for exactly this
reason.

Laravel's stock `database` drivers are never used for any of the three: their tables would
sit in the landlord database, where one tenant's sessions, cache entries and job payloads
are reachable from another tenant's request (`AGENTS.md` rule 8). The `file` drivers are not
used either, because they are per app server. The stock `failover` cache store and
`failover` queue connection are switched off, because both fell back to the landlord
database.

**Outside `local` and `testing` the application refuses to boot** unless the cache, session
and queue all resolve to Redis and `REDIS_HOST` and `REDIS_PREFIX` are set
(`OpenTibbStack\Core\Tenancy\RedisRequirements`). Like the `OTS_CENTRAL_DOMAIN` guard above,
it is not relaxed for console commands, so a production host needs these values in its real
environment **before** `composer install` runs `package:discover`.

**What follows a tenant, and what does not.** The cache and the session do: a switch-tenant
task each moves the key prefix to `ots:t:<id>:` while a tenant is current and to
`ots:central:` when none is, so every `Cache::` call and every session read in a tenant
request is scoped without the caller doing anything. The trailing colon is deliberate —
without it tenant 1's prefix would be a prefix of tenant 12's. **The queue does not follow a
tenant yet**; that is task T9's.

**Why the session has a task of its own.** It looks like it should ride the cache, since
Laravel builds the Redis session handler out of the cache store. It cannot:
`SessionManager::createCacheHandler()` clones the cache *repository* and
`Illuminate\Cache\Repository::__clone()` clones the store, so the handler holds its own copy
and the cache task's prefix never reaches a session key. Measured both ways — with the
handler built before a tenant was current, and with it built after — in
`tests/Feature/TenantCachePrefixTest.php`, which is also where both build orders are proved
correct now.

**When Redis is down, every one of them fails closed.** No fallback store, no fallback
queue, no file sessions: a cache that silently empties is a rate limit and a permission
cache that stopped working, and a `sync` fallback would run a tenant's job inside someone
else's request. Redis down is the platform being down, like the landlord database being
down.

Never commit `.env`, and never paste its contents into an issue, a pull request or a chat
with an AI coder. `.gitignore` already excludes it.

Confirm the install:

```sh
composer check
```

## Migrations

Migrations are split into two folders, one per side (`AGENTS.md` rule 23):

| Folder | Runs | With |
| --- | --- | --- |
| `database/migrations/landlord/` | once, on the central database | `php artisan ots:migrate-landlord` |
| `database/migrations/tenant/` | once per tenant database | `php artisan ots:migrate-tenants` |

`database/migrations/` itself holds no migrations. A file left there would be run by
neither command, so `tests/Architecture/MigrationFolderTest.php` fails CI if one appears.

**Laravel's own migrate commands are disabled.** `migrate`, `migrate:install`,
`migrate:status`, `migrate:rollback`, `migrate:reset`, `migrate:refresh` and
`migrate:fresh` all default to the default connection and the whole migrations
directory, which is the wrong thing to do in an app with one database per tenant. Each
one now prints what to run instead and exits non-zero.

| Command | What it does |
| --- | --- |
| `php artisan ots:migrate-landlord` | run the pending landlord migrations; `--pretend`, `--step`, `--force` |
| `php artisan ots:migrate-landlord-status` | show which landlord migrations have run |
| `php artisan ots:migrate-landlord-rollback` | roll back, **local and testing only**; `--step=`, `--batch=`, `--pretend` |
| `php artisan ots:migrate-tenants` | run the pending tenant migrations in every tenant's own database (see **Tenant migrations** below) |
| `php artisan ots:make-migration <name> --landlord\|--tenant` | create a migration in the right folder |

Rollback is refused outside `local` and `testing`, and the refusal has no override flag.
In production a released migration is never edited or undone (rule 23); the way back is a
new forward migration.

`php artisan make:migration` writes to `database/migrations/`, which is the one folder a
migration must not sit in. Use `ots:make-migration` and pass the side:

```sh
php artisan ots:make-migration create_tenants_table --landlord
php artisan ots:make-migration create_patients_table --tenant
```

### Tenant migrations

`php artisan ots:migrate-tenants` runs the pending migrations in
`database/migrations/tenant/` inside each tenant's own database, as that tenant's own
MySQL user. That folder is empty today: task T3a shipped the command, not a migration, and
the first tenant migration lands with the tenant models in Phase 2.

| Option | What it does |
| --- | --- |
| `--tenant=` | one tenant, by **id or subdomain**, repeatable. Selects that tenant whatever its state |
| `--state=` | run on these states instead of the default, repeatable |
| `--force` | skip the production confirmation prompt |
| `--pretend` | print the SQL instead of running it. Changes nothing and is not audited |
| `--step` | record each migration in its own batch |
| `--stop-on-failure` | stop at the first tenant that fails instead of continuing |

**By default it migrates tenants in `active` and `read-only` only.** `suspended` and
`exited` are opt-in with `--state`, and neither is refused. Decision 0008 names the four
states and says data is kept in all of them; it does not say whether a schema change runs
in a given state, so this default is a build choice:

- `read-only` refuses every state-changing *request*. A migration is operator maintenance,
  not a request, and a read-only practice still has to be able to read its records, which
  means its schema has to match the code serving them.
- `suspended` is excluded for two reasons. A tenant being created right now is suspended
  for the whole of `CreateTenant`'s work and is flipped to `active` last, so a default that
  included suspended could put a second migrator inside a database that is being created.
  And every creation that failed from the `CREATE DATABASE` step onward leaves a suspended
  row whose database is empty and whose MySQL account may not exist, so including them
  would make failure the normal output of a healthy run.
- `exited` has no access except the platform admin's exit tools, and `--state=exited` is
  how an operator says this is one of them.

**The cost of that default is schema drift on suspended tenants.** A practice suspended for
non-payment for six months comes back behind the code. **A resumed tenant must be migrated
before it serves requests** — `php artisan ots:migrate-tenants --state=suspended` before
the state change, or `--tenant=<subdomain>` after it. Making that part of resuming a tenant
belongs to the state commands (task T11) and is not built here.

**What each tenant's outcome means:**

| Outcome | Meaning |
| --- | --- |
| `migrated` | migrations ran, and the run is audited as `tenant.migrated` |
| `up to date` | nothing was pending. A success, and not audited |
| `pretended` | `--pretend`, so nothing changed |
| `unreachable` | that tenant's own MySQL account could not reach its own database |
| `failed` | a migration threw |

`unreachable` and `failed` are different outcomes on purpose. Before migrating a tenant the
command proves that tenant's account can reach that tenant's database, so a tenant whose
account or database is missing is told apart from a migration with broken SQL instead of
both arriving as the same exception. **Nothing is repaired either way**: no database is
created, no account is created, no grant is issued and no tenant row is changed.
`ots:tenant-orphans` is what reports what a failed creation left behind (see **Orphan
detection** below).

**One tenant failing does not stop the others.** The run continues so that one practice's
broken migration cannot leave the rest behind code that is already deployed, and it exits
non-zero when any tenant failed or was unreachable. Pass `--stop-on-failure` for the other
behaviour.

| Exit code | When |
| --- | --- |
| `0` | every selected tenant came out `migrated`, `up to date` or `pretended` |
| `1` | any tenant was `unreachable` or `failed`, any audit entry could not be written, or the selection itself was refused (an unknown state, or a `--tenant` value matching nothing) |
| `1` | another run holds the migration lock, Redis could not be reached, or the lock was lost mid-run |

A run refused by the lock exits `1`, not `0`. That is a deliberate difference from Laravel's
`--isolated`, which exits `0` so a cron job looks healthy: an operator's migration run that
migrated nothing must not report success.

**A re-run is the recovery.** The migrator skips what each tenant's own `migrations` table
records, so a re-run picks up only that tenant's pending migrations. The one case a re-run
does not fix is a single migration that failed halfway: MySQL does not roll back DDL, the
migration is not recorded, so it runs again from the top against a database that already
holds half of it and fails again. That one is fixed by hand, by a human reading the
application log.

**The output names a tenant by `id` and `subdomain` and by nothing else.** No practice name
(decision 0015), no database name, no MySQL user, and never the driver's own message — a
`QueryException` carries the statement and its bindings. Failures go to the application
log.

### The migration lock

**Both migration commands hold a platform-wide lock in Redis for the whole of their run, and
there is no flag to run without it.** `--isolated` and Laravel's `Isolatable` are gone from
both: that lock was opt-in, and it sat on whatever the cache store happened to be, which on
one app server is a file on that server's disk. Two app servers, or one operator who forgot
the flag, could therefore both migrate the same database — and neither run could tell, since
both see the same migration pending and MySQL does not roll back DDL. Passing `--isolated`
now exits non-zero with "The '--isolated' option does not exist."

| | |
| --- | --- |
| Keys | `<REDIS_PREFIX>ots:lock:migrate-tenants` and `<REDIS_PREFIX>ots:lock:migrate-landlord` |
| Store | the `ots_locks` cache store, Redis connection `default`, prefix empty |
| Owner | `<host>:<pid>:<8 random bytes>`, written as the key's value |
| TTL | `OTS_MIGRATION_LOCK_TTL`, default 900s, clamped to 60–3600s |

Two keys, not one: the two commands write to different databases, so a long tenant run has
no reason to block a landlord deployment. The keys hold no hostname, no pid and no
environment, and they sit on a store whose prefix nothing moves, so every app server
computes the same string. `REDIS_PREFIX` is the one part that an operator controls, which is
why it must match across app servers.

**`ots:migrate-tenants` re-checks and refreshes its ownership before each tenant**, never
during one. So the TTL has to exceed your longest single tenant migration: a migration that
runs for longer loses the lock while it is still working, and the run then stops at the next
tenant and exits 1. `ots:migrate-landlord` has no refresh at all — it is one unit of work,
not a loop — so a landlord migration longer than the TTL finishes with the lock already
expired.

When another run holds it:

```
Another run holds the migration lock, so nothing was migrated. Held by [web-02:41821],
expiring in 812 second(s). This lock is platform-wide: it is the Redis key
[ots-production:ots:lock:migrate-tenants], not a file on this host, so the other run may
be on another app server.
```

**When Redis cannot be reached, the command refuses and exits 1. It never runs unlocked**, in
any environment, and there is no fallback store and no override flag. A migration run with no
lock is the thing the lock exists to prevent.

**A crashed run unblocks itself.** The key carries a TTL, so the next run takes it once that
expires; nothing has to be deleted by hand, and there is deliberately no `--force-unlock`
flag. If you cannot wait out the TTL, delete the one key — and only when you are certain no
run is alive, because deleting it while one is running re-opens the defect:

```sh
redis-cli DEL "${REDIS_PREFIX}ots:lock:migrate-tenants"
```

### Migrations in tests

`Illuminate\Foundation\Testing\RefreshDatabase` runs `migrate:fresh`, which is one of the
blocked commands, so tests that need the landlord schema use
`Tests\Support\RefreshesLandlordDatabase` instead. It drops every table on the landlord
connection and runs `ots:migrate-landlord`, and it refuses to do either unless the
environment is `testing` and the database name ends in `_testing`. Tests that need tenant
databases as well use the isolation harness below, which builds them through the real
creation path.

Dropping and migrating the whole landlord schema before every test cost about 0.57 seconds
a test, paid by roughly 500 tests, and grew by about a minute of suite time for every
landlord migration added. So task P2-T0c split it into three traits, task P2-T0d added the
fourth for the real-tenant files, and a test file picks the cheapest one it can honestly
use:

| Trait | What it does per test | For |
| --- | --- | --- |
| `Tests\Support\MigratesLandlordOnce` | nothing | tests that read the schema and write nothing |
| `Tests\Support\RollsBackLandlordRows` | opens a transaction, rolls it back | tests that write landlord rows and run no DDL |
| `Tests\Support\CleansLandlordRows` | deletes the rows of the four tables the suite writes | tests that provision real tenants, which run DDL and so cannot hold a transaction |
| `Tests\Support\RefreshesLandlordDatabase` | drops every table, migrates again | tests that re-migrate, damage the schema or own the migration lock |

The first three build the schema once for the whole process. They check on the first test
whether the `migrations` rows are exactly the landlord migration files, and rebuild when
they are not — so adding a migration, or a run killed half way through a rebuild, rebuilds
by itself. A file on the last trait marks the process dirty when it finishes, because
dropping a table and deleting its migrations row leaves the rows looking correct over a
schema that is missing a table; the next test then rebuilds rather than trusting the rows.

`CleansLandlordRows` never touches `landlord_audit`, because the audit log is append-only
(`AGENTS.md` rule 20) and a test harness is no exception to it. Audit entries therefore
accumulate for the life of the process, and a test that asserts what it audited counts the
entries after its own `$landlordAuditBaseline` rather than the rows in the table.

Two things to know:

- **Run one suite at a time.** Every run shares `ots_testing`, the `ots-testing:` Redis
  keyspace and one migration lock, so two runs at once corrupt each other's rows and each
  other's schema. This was true before task P2-T0c and is still true; the failures are just
  rarer now, and therefore more confusing. Pest's `--parallel` is not supported for the
  same reason.
- **Editing a migration that has already run is not detected.** `AGENTS.md` rule 23 forbids
  editing a released migration, but while one is still unreleased and being worked on its
  file name does not change, so the row check sees nothing. Force a rebuild for the run:

```bash
# PowerShell
$env:OTS_TEST_REBUILD_LANDLORD = "1"; php vendor/pestphp/pest/bin/pest; Remove-Item Env:\OTS_TEST_REBUILD_LANDLORD

# bash
OTS_TEST_REBUILD_LANDLORD=1 php vendor/pestphp/pest/bin/pest
```

`database/migrations/tenant/` is empty, so the tests for `ots:migrate-tenants` need a
tenant migration that is real but is not a released file in that folder. They point the
application's database path at `tests/Fixtures/TenantMigrations` for the duration of one
test (`Tests\Support\UsesFixtureTenantMigrations`), which is all it takes, because
`TenantMigrations::path()` reads `$app->databasePath()`. Nothing is ever written into the
application's own migration folder, so a test run that dies leaves no stray migration
behind, and there is no test-only branch in the command.

### The tenant isolation harness

`Tests\Isolation\CreatesIsolatedTenants` (task T7) is the harness MASTERPLAN Phase 1
deliverable 9 calls "the tenant-isolation test suite used by all later phases". It builds
two real tenants through `OpenTibbStack\Core\Tenancy\CreateTenant` — the same action the
creation command and the Phase 5 platform-admin screen use — so every tenant under test has
its own database, its own MySQL account, that account's grants on that one database and the
tenant schema inside it. Nothing in the harness writes a `CREATE USER` or a `GRANT` of its
own. It needs the two grants listed under **Databases** above, and it fails loudly naming
the missing privilege rather than skipping.

**The two tenant ids are decimal prefixes of one another** — `N` and `N * 10`, so
`ots_t_1234567_testing` and `ots_t_12345670_testing`. The database argument of `GRANT` is a
LIKE pattern, so a grant one wildcard too wide would cover the second tenant's database as
well; two unrelated ids would not notice.

| File | What it proves |
| --- | --- |
| `tests/Feature/Isolation/TenantIsolationMatrixTest.php` | every registered surface keeps each tenant to its own data; every tenant account refused on every other tenant database, both directions, and each one reaching its own |
| `tests/Feature/Isolation/TenantIsolationHttpTest.php` | the same for rows over real requests, through the host gate: tenant A's host, the central host, tenant B's host, nothing reset in between |
| `tests/Feature/Isolation/TenantIsolationCoverageTest.php` | every tenant-scoped surface is either proved or declared unwired with a witness |
| `tests/Feature/Isolation/TenantModelCoverageTest.php` | no tenant model exists without an isolation case, proved against a fixture |

**How a later task registers a surface.** Implement `Tests\Isolation\IsolationCase` — one
method to prepare the resource, one to write a marker, one to read back what the current
tenant can see, one to read with no tenant current — and list the class in
`Tests\Isolation\IsolationRegistry::cases()`. The case supplies access only; the matrix
decides what isolation means and asks the same three questions of every surface: the tenant
sees its own marker, sees no other tenant's marker, and with no tenant current the read is
either refused or sees nothing. A tenant model also goes in
`IsolationRegistry::coveredTenantModels()`, and a model found under
`…\Models\Tenant\` that is not listed there fails the suite.

**Surfaces that are not wired yet are listed, never skipped.** File storage does not follow a
tenant today, and decisions 0005 and 0006 name a per-tenant encryption key and
a per-tenant search index that arrive in Phase 3. Each is a
`Tests\Isolation\PendingSurface` carrying a **witness**: an expression that must hold while
the surface is unwired — no switch-tenant task for it, and the configured store still the
shared one. The coverage test asserts the witness, so the entry is a measured statement
rather than a comment. The day the surface is wired the witness goes false, the suite fails,
and the message names the surface and says to register an isolation case.

**What it leaves behind** is the same as every other real-tenant test: nothing, once
teardown has run. Tables, MySQL accounts and the databases themselves are all dropped (task
T9b). A run killed before its teardown still leaves an empty database behind; see **Tenants
created by the test suite** below for the SQL that lists and removes those.

**What the suite does to Redis.** Everything the tests write is under the `ots-testing:`
prefix that `phpunit.xml` sets, which is distinct from any prefix a developer's own platform
uses. No test runs `FLUSHDB` or `FLUSHALL`, and no test deletes a key it did not write: the
isolation harness forgets its probe cache entry and its probe session per tenant by name,
both carry a TTL, `Tests\Support\ForgetsTestRedisKeys` removes what is left under that one
prefix after every test, and
`Tests\Support\ClearsMigrationLocks` removes the two migration lock keys by name — refusing
unless the environment is `testing` and the prefix ends in `-testing:`. That last one is
there so a test killed mid-run cannot fail the next fifteen minutes of runs with a lock
nobody holds.

#### Leftovers from the old task T5b harness

Task T7 replaced `Tests\Support\CreatesTenantDatabases`, which built two tenant databases
and two MySQL accounts with hand-written statements before the creation command existed.
Nothing creates or uses these four any more. A machine that ran the suite before task T7
still has them, and removing them is a manual job:

```sql
DROP DATABASE ots_tenant_a_testing;
DROP DATABASE ots_tenant_b_testing;
DROP USER 'ots_t_a_testing'@'%';
DROP USER 'ots_t_b_testing'@'%';
```

`scripts/clean-test-databases.ps1` (see **Clearing them with the script** below) lists both
databases — `` ots\_tenant\_%\_testing `` is one of its two patterns — and lists both
accounts for you to drop by hand. It never drops an account.

### Tenants created by the test suite

`Tests\Support\CreatesTenantsForReal` (task T6) runs the real creation path against the
real MySQL server: a database, a MySQL account, a `GRANT` and the tenant migrations, for
every test in `tests/Feature/CreateTenantTest.php`,
`tests/Feature/CreateTenantFailureTest.php` and
`tests/Feature/CreateTenantCommandTest.php`.

The provisioner refuses a database that already exists, because a database that is already
there is either another tenant's data or an orphan. So the harness cannot reuse names, and
it does not try to: it pushes the `tenants` auto-increment to a fresh random base in every
test, and `OTS_TENANT_DATABASE_SUFFIX=_testing` in `phpunit.xml` makes every name it
creates end in `_testing`. That suffix is honoured in the `testing` environment only;
anywhere else a tenant database is named exactly `ots_t_<id>`.

After each test it drops every table, every MySQL account and every database it created
(task T9b, widened to accounts by task T12 — see below). The database drop is the one `DROP DATABASE` the statement policy permits:
`BypassPurpose::TestTenantDatabaseTeardown`, in the `testing` environment only, one
statement at a time, and only for a name of the form `ots_t_<digits>_testing` — so a
production tenant database, which carries no `_testing` suffix, is unreachable. Only the
names the running test process allocated are dropped; nothing sweeps the server by pattern,
so a second suite run's live databases are never in the drop set. Run the suite once at a
time all the same: two concurrent runs share the landlord test database and already destroy
each other's work.

A run killed hard — Ctrl-C, a fatal error, a lost connection — can still leave an empty
`ots_t_<id>_testing` database behind, and so can an older run from before task T9b. Listing
and removing those is a manual job:

```sql
SELECT schema_name FROM information_schema.schemata
WHERE schema_name LIKE 'ots\_t\_%\_testing';

-- then, for each one:
DROP DATABASE `ots_t_123456789_testing`;
```

**MySQL accounts are dropped from a registry too, from task T12.** The account drop used to
read the `tenants` rows that survived the test, which misses two cases: an account whose row
the test deleted (`tests/Feature/TenantOrphansRealTest.php` deletes one on purpose, to make
an orphan) and an account created with no row at all, through `occupyAccount()`. Either left
a `ots_t_<id>_testing` MySQL account on the server after a green run. `Tests\Support\TestTenantAccounts`
is the account registry, in the same shape and with the same guards as the database one: only
names this process registered, the `ots_t_<digits>_testing` pattern checked when a name is
remembered and again at the drop, the `testing` environment required, a three-attempt cap,
never thrown and never a sweep of the server. The drop goes through
`TenantDatabaseProvisioner::dropAccount()`, which is the production rollback path, so the
account host comes from configuration and **no new statement-policy bypass is involved** —
unlike `DROP DATABASE`, `DROP USER` is already permitted on a guarded connection.

**A teardown that gives up says so once, not in every run.** Three failed drops abandon a
name, with a line naming it and the driver's reason. The destination of that line is
swappable, so the test that drives the retry cap on purpose captures and asserts it instead of
printing it; every other caller writes to STDERR, where a real give-up belongs. `Tests\TestCase::tearDown()`
puts the destination back after every test.

A full suite run that completes leaves none of them behind (task T9b). The figures this
section used to carry — 44 from the tests that build two tenants each, plus the tenant
creation tests and two from `tests/Feature/TenantOrphansRealTest.php` — describe how many
databases a run *creates*, not how many it leaves.

### Clearing them with the script

`scripts/clean-test-databases.ps1` does the listing and the dropping above. It is for a
development machine only: nothing in the application calls it and CI never runs it.

```powershell
# List what would be dropped. Drops nothing.
powershell -ExecutionPolicy Bypass -File scripts\clean-test-databases.ps1

# Same list, then type YES to drop it.
powershell -ExecutionPolicy Bypass -File scripts\clean-test-databases.ps1 -Drop

# The matched names only, on the success stream too. Drops nothing.
powershell -ExecutionPolicy Bypass -File scripts\clean-test-databases.ps1 -ListOnly
```

- It **prompts for the MySQL user** and lets the `mysql` client prompt for the password
  (`-p`). It never reads `.env` and takes no password on the command line, so no credential
  reaches the script, the process list or the shell history.
- It matches **exactly two patterns**, `` ots\_t\_%\_testing `` and
  `` ots\_tenant\_%\_testing ``, written into the script as constants. There is no parameter
  for a pattern.
- It **drops nothing by default**. Dropping needs the `-Drop` switch *and* the word `YES`
  typed at the prompt.
- Every name is checked a second and a third time in PowerShell, against
  `^ots_(t|tenant)_[A-Za-z0-9_]+_testing$` and against a never-drop list that holds
  `ots_landlord`, `ots_testing`, `mysql`, `information_schema`, `performance_schema` and
  `sys`. A name that fails either check is reported and skipped.
- It **never drops a MySQL account.** Leftover accounts matching `` ots\_t\_%\_testing ``,
  and the two the old task T5b harness created, are listed with the `DROP USER` statement
  to run by hand. Reading `mysql.user` needs a privilege a development account does not
  have, so if the listing is refused the script prints the query to run as root instead.
- `-ListOnly` prints the matched databases and stops: no account listing, no dry-run
  banner. The names also go to the success stream, so a calling script receives a string
  array instead of parsing the printed lines. It skips the second `mysql` invocation, so a
  listing run asks for the password once rather than twice. `-ListOnly` together with
  `-Drop` is refused before the `mysql` client is even looked for.
- `-MySqlUser <name>` skips the user prompt. `-Credential <pscredential>` skips both
  prompts, for a caller that already asked — see **Handing the password over** below.

### Handing the password over

**This is for a local development machine only.** Nothing in the application, in CI or on
a server uses it.

Without `-Credential`, nothing changed: `clean-test-databases.ps1` prompts for the user,
the `mysql` client prompts for the password through `-p`, and **no password reaches
PowerShell at all**. That original statement still holds — but only on this path.

With `-Credential`, `check-task.ps1 -WithDatabaseCheck -MySqlUser <name>` asks for the
password once (`Read-Host -AsSecureString`, nothing echoed), holds it as a `PSCredential`
and passes the object in-process to both listing runs, so one prompt covers a whole task.
Each `mysql` call is then started through `System.Diagnostics.Process` with the password
written into **that one child's environment block** as `MYSQL_PWD`. It is not on any
command line, not in a file, not in `$env:` of your session, not in the log, not on screen
and not in an error message.

What that does **not** cover, stated plainly:

- While each `mysql` call runs — roughly a second, twice per task — another process
  running as the same user, or an administrator, can read that child's environment block.
  MySQL's own manual calls `MYSQL_PWD` insecure for this reason.
- A PowerShell or .NET string cannot be wiped from memory. `SecureString` and
  `PSCredential` narrow the window; they do not close it. The plaintext exists on the
  managed heap until the garbage collector gets to it.

Two guards hold the blast radius down, and both refuse before the `mysql` client is looked
for and before anything is prompted:

- `-Credential` is accepted only when `-MySqlHost` is a loopback address — `127.0.0.1`,
  `::1` or `localhost`.
- `-Credential` with `-Drop` is refused outright. The `-Drop` flow keeps the client's own
  password prompt and is otherwise untouched.

If a listing fails — a wrong password, a server that is not running — the run stops there,
before the review starts, so a typo costs a second rather than the four minutes the checks
take.

### Running the review and the database count as one command

`scripts/check-task.ps1` is the single command to run before committing a task. By default
it runs `scripts/review-task.ps1` and nothing else — that is the whole of it for a task
with no database code.

```powershell
# The review only.
powershell -ExecutionPolicy Bypass -File scripts\check-task.ps1

# The review, plus a count of the leftover test tenant databases before and after it.
# Two password prompts, one per count.
powershell -ExecutionPolicy Bypass -File scripts\check-task.ps1 -WithDatabaseCheck

# The same, with one password prompt for the whole task.
powershell -ExecutionPolicy Bypass -File scripts\check-task.ps1 -WithDatabaseCheck -MySqlUser ots_dev

# This script's own checks. No database, no git, no network.
powershell -ExecutionPolicy Bypass -File scripts\check-task.ps1 -SelfTest
```

- `-WithDatabaseCheck` (aliased `-WithDb`; not `-Db`, which PowerShell's own `-Debug`
  parameter already holds) runs `clean-test-databases.ps1 -ListOnly` before the review
  (N1) and again after it (N2), compares the two name sets itself and prints either
  `N1 == N2  (Matched: 7 database(s))` or the difference, naming what the run left behind.
- It **drops nothing.** It passes `-ListOnly` and never `-Drop`. The `-Drop` flow stays a
  separate command and is unchanged.
- **Without `-MySqlUser` it handles no password.** Each listing run lets the `mysql`
  client prompt for the password itself, as running the script by hand does. That is two
  prompts for a whole task rather than the four the two runs used to cost. With
  `-MySqlUser <name>` the password is asked once, here, and reused for both counts — one
  prompt for the whole task. See **Handing the password over** above for what that costs.
- **The screen stays short.** It shows the review's flags section, the Deptrac report, the
  Pest tests and duration lines, any failure line from the check run, a `still running,
  45 s` line every 15 seconds while the review is quiet, and the N1/N2 verdict.
  Everything else goes to a log under `%LOCALAPPDATA%\OpenTibbStack\check-task\`, outside
  the repository. Each log line is written and flushed as it arrives and the file is
  shared for reading, so the run can be watched live with
  `Get-Content -Wait <log> ` from another terminal. The log path is printed at the start
  and the end, and a failing run also prints the last 30 log lines, so a line the screen
  filter does not recognise cannot hide a failure. The heartbeat is screen only and is
  never written to the log.
- **The review runs as its own process**, started through `System.Diagnostics.Process`
  with both streams redirected and read line by line. Its standard error is read from the
  stream rather than merged with PowerShell's `2>&1`, which turns each stderr line into an
  error record and, under `$ErrorActionPreference = 'Stop'`, makes the first one
  terminating — composer echoes every script line it runs to standard error, so that
  mattered on the very first check. The CLIXML envelope a child PowerShell adds to a
  redirected error stream is dropped; native text is untouched.
- **Both child streams are decoded as UTF-8 and the log is written as UTF-8 without a
  byte order mark**, so `Get-Content -Encoding UTF8` reads back exactly what the checks
  printed. Without the decode, .NET uses the parent console's OEM code page: Pest's check
  mark arrives as the UTF-8 bytes `E2 9C 93`, is read as three CP850 characters and is
  stored as those three characters, so the log itself is wrong and not only its display.
  On screen the script also sets `[Console]::OutputEncoding` to UTF-8 for the run and puts
  the original back afterwards; a console font without the glyph still shows a box, which
  is a font matter and not a log matter. The heartbeat and every allowlist pattern are
  ASCII, so none of this changes which lines are kept.
- **A line is matched with its colouring and indentation ignored**, and kept, logged and
  printed as it arrived. Pest colours its output through Termwind, which emits ANSI
  whether or not standard output is a terminal, so its summary lines reach the filter as
  an escape sequence followed by three spaces; Deptrac and PHPStan go through Symfony
  Console, which drops colour when output is redirected. Every pattern therefore allows
  leading whitespace, and escape sequences are stripped before matching: PHPStan's
  verdict is indented by a space, Deptrac's table by two and Pest's summary by three.
- **It never kills the review.** If the wrapper itself fails while the review is still
  running, it waits for the review to end, says so, counts the leftover databases anyway
  and reports the error last.
- **Exit code 0 when the checks pass**, even with items flagged for review: a normal task
  review carries expected flags. Non-zero only when the check command failed, `php` is not
  on `PATH`, N1 and N2 differ, or the script itself failed.

`php artisan ots:tenant-orphans` reports leftovers like these from inside the application:
an empty database with no tenant row comes out as `database_without_row`, and one of these
accounts as `account_without_row`. It drops nothing — see **Orphan detection** below. CI
starts from a fresh MySQL server on every run, so nothing accumulates there.

## Tenancy

Tenancy runs on `spatie/laravel-multitenancy` v4 (decision 0003), required by
`packages/core` and configured in `config/multitenancy.php`.

Two connections, named explicitly in `config/multitenancy.php` so that neither side ever
depends on whatever `database.default` happens to be:

| Connection | Reaches |
| --- | --- |
| `landlord` | the central database: tenants, identities, other shared data |
| `tenant` | the current tenant's database — a template, see below |
| `provisioning` | the server, to create a tenant's database and MySQL user — operator credential, see Databases above |

The `tenant` connection in `config/database.php` sets `database`, `username` and
`password` to the empty string, and nothing in the environment can fill them. Each tenant
has its own database and its own MySQL user that can reach only that database, so all
three values belong to the tenant's row in the landlord `tenants` table — the password
through the `TenantDatabasePassword` cast — and the switch-tenant task is the only code
that puts them on the connection.

There is no fallback on purpose, and the rule that follows from it is a requirement on
that task: **using the tenant connection with no current tenant must throw.** A
development fallback to the landlord credentials would turn a missing tenant into a
working connection to the wrong database, which is the one failure mode that must never
be quiet. `OpenTibbStack\Core\Tenancy\TenancyServiceProvider` enforces the configuration
half of this at boot: it refuses to boot if either connection name is missing, if a named
connection does not exist, or if the tenant connection carries any of the three
per-tenant values.

### One host rule

Since task T5 a request is served only if its `Host` header is one of two things:

- **exactly one of the central hosts** (`OTS_CENTRAL_HOSTS`, defaulting to
  `OTS_CENTRAL_DOMAIN` alone, locally `ots.test`), which hold no tenant and serve the
  central side; or
- **a host that resolves to a tenant** (`<subdomain>.ots.test`), which is then made
  current.

Everything else gets the neutral not-found page, **on every route, in every environment**:
an unknown subdomain, a reserved one, a malformed one, several labels below the central
domain (`a.b.ots.test`), a host outside the central domain, and a request with no `Host`
header. A tenant of any state resolves — `suspended` and `exited` included — because what
a state permits is enforced by tasks T10 and T11, and a finder that hid a suspended tenant
would say "this practice does not exist" instead of showing the notice page decision 0008
requires.

**The central side is a list of hosts** since Phase 2 task T8, held by
`OpenTibbStack\Core\Tenancy\CentralHosts` and read from `OTS_CENTRAL_HOSTS`. Unset means
the central domain alone, so nothing about an existing deployment changed. Every entry
behaves exactly as the single host did: holds no tenant, forgets one a previous request in
the process left current, serves the central routes, and refuses a tenant-only route with
the same bytes. A listed host is answered before the finder is reached, so a central host
is never looked up as a tenant; the other direction is closed at boot, where a listed host
one label below the central domain is refused unless that label is in `ReservedSubdomains`
— a reserved label is never issued to a practice, so the two can never collide. Entries are
refused rather than repaired: `OTS.TEST`, `ots.test:8443`, `ots.test.` and a space after a
comma are each a boot failure naming the entry. Boot reads no database to check any of
this.

The rule lives in `OpenTibbStack\Core\Tenancy\ResolveTenant`, prepended to the global
middleware stack, so it is applied before routing, before the session starts and before a
cookie is queued. `ots.tenant` (`RequireTenant`) is what a tenant-only route group
declares; it is registered ahead of `StartSession` in the middleware priority list, so a
refusal there sets no cookie either.

**The one exemption is the exact path `/up`**, Laravel's health endpoint, which answers on
any host. A load balancer, a deployment script and an uptime check call it, and it has to
answer before DNS, `OTS_CENTRAL_DOMAIN` or the `tenants` table are necessarily right —
otherwise a misconfiguration this rule is meant to report looks identical to the whole
application being down. The exemption is the exact path: `/up/x` and `/upload` are not
exempt.

**Laravel's trusted-hosts setting is not this rule and cannot be.** It runs as middleware,
which is after spatie's boot-time tenant determination, and it switches itself off in the
`local` environment and under the test runner. Its patterns are built from the same central
hosts — `CentralHosts::trustedHostPatterns()`, one wildcard over the central domain plus
one anchored pattern per central host outside it — but its job here is URL generation and
redirects. The control that stops a forged
host from selecting a tenant is the finder: it reads the `Host` header and never
`X-Forwarded-Host`, so no trusted-proxy setting can change which tenant a request reaches.
In production the web server is configured with `server_name ots.test *.ots.test` and
`proxy_set_header Host $host`, so a host nobody serves never reaches PHP.

The not-found page is one response for every cause — same status, same bytes, same headers
— and it says nothing: no host, no platform name, no tenant name, no link, and nothing
loaded from a third party. That is deliberate. An answer that differed by cause would let a
stranger tell "no such practice" from "that name is reserved" from "wrong host for that
practice", and from those three the platform's practice list can be enumerated. A request
that asks for JSON gets the same nothing as JSON. If the **landlord database cannot be
reached**, the request fails closed with a `503` and a different page: an outage is never
reported as an address that does not exist.

### The database connection follows the tenant

Since task T5b, making a tenant current points the `tenant` connection at that tenant's own
database, as that tenant's own MySQL user, with the password read through the
`TenantDatabasePassword` cast. `OpenTibbStack\Core\Tenancy\SwitchTenantDatabase` is the
task, registered in `switch_tenant_tasks`; `TenantConnection` is where the behaviour lives.

- **All three values are checked before any of them is written**, so a broken tenant row
  never leaves the connection half filled with one tenant's database and another's login.
- **The database name and the username have to be word characters only** (64 and 32
  characters, MySQL's own limits). That is DSN and SQL safety, not a naming convention:
  both travel into the connection string rather than being bound as parameters. Task T6
  owns the naming convention and may tighten this, never loosen it.
- **The connection is purged, not reconnected.** The next use re-resolves it, which is also
  what re-attaches the statement policy to it. So an unreachable tenant database — wrong
  host, database not created yet, password MySQL rejects — surfaces as a `QueryException`
  at first use, not when the tenant is made current.
- **Using the connection with no current tenant throws** `TenantDatabaseUnusable`, from a
  connection resolver, before the driver is asked for anything. On forget, the connection
  goes back to that fail-closed template.

**Resolution happens while the service providers boot, so the switch does too.** Spatie
determines the current tenant during boot, before any middleware runs, and `ResolveTenant`
then reuses the memoised answer instead of resolving again. One consequence is worth
knowing: **`/up` is exempt from the host rule but not from tenancy.** On
`demo.ots.test/up` the tenant has already been made current by the time the middleware
waives the path, so a tenant whose row cannot produce a connection returns `500` on `/up`
for that host. Point health checks at the central host, `ots.test/up`, which holds no
tenant and switches nothing.

### A tenant lives for one request and no longer

Task T7 measured a defect and recorded it rather than fixing it: nothing gave the current
tenant up when a request ended, so in a process that serves more than one request the next
one inherited it, and a tenant-only route reached afterwards on the central host was served
with the previous tenant's data. Task T9 closed it, in two places in `ResolveTenant`:

- **the central host forgets.** A central request holds no tenant, so it now *holds none*
  rather than merely failing to set one;
- **`terminate()` forgets when the request ends**, so all four registered switch-tenant tasks
  run their `forgetCurrent()`: the connection goes back to its blank template, and the cache,
  session and queue go back to the central names.

Under PHP-FPM, which is how OTS runs (decision 0002), every request already got a fresh
process, so this fixed nothing that was reachable in production — and everything that would
have been the moment a worker or Octane served a request.

One ordering is load-bearing and is a property of *where the middleware is registered* rather
than of the class. `bootstrap/app.php` prepends `ResolveTenant` to the **global** stack.
Laravel terminates route middleware before global middleware, and `StartSession` reaches a
request through the `web` group, so the session is written under the tenant's own prefix and
only then does the prefix go back to central. Moving `ResolveTenant` into the `web` group, or
`StartSession` into the global stack, would reverse that and write every tenant session into
the central key space —
`tests/Feature/Isolation/TenantIsolationHttpTest.php` asserts the tenant prefix on the
session key so that change fails a test rather than going unnoticed.

### Creating a tenant

```sh
php artisan ots:create-tenant demo
```

The subdomain is the one argument. Everything else is decided by the framework: the
practice name is **prompted for**, and the database name, the MySQL account and its
password are generated.

- **The practice name is never a command-line argument.** `tenants.name` is classified
  `encrypted` (decision 0015), and an argument is written to the shell history and visible
  in the process list to every account on the machine. The command therefore refuses to run
  with `--no-interaction`; automation uses `OpenTibbStack\Core\Tenancy\CreateTenant`
  directly, which is what the isolation harness (task T7) does and what the platform-admin
  screen (Phase 5 deliverable 5) will do. The name is not printed back: the confirmation
  line names
  the tenant by id and subdomain.
- **The subdomain is normalised** — trimmed and lowercased — shown back, and then checked
  against the same reserved list and format rules the tenant finder uses. A reserved or
  malformed name is refused before anything is written.
- **The database and the MySQL account are both named `ots_t_<id>`**, from the tenant's own
  primary key. The password is 32 bytes of `random_bytes()` as hexadecimal, stored through
  the encrypted cast, shown nowhere and logged nowhere.
- **The row goes in `suspended` and is flipped to `active` last**, only once the database,
  the account, the grants, the tenant migrations and the seeding of the practice's defaults
  have all succeeded. Both state changes share a transaction with their audit entry:
  `tenant.creation_started`, then `tenant.created`.
- **The practice comes out with its three built-in roles and no users.** Step 7 seeds
  `Tenant Admin`, `Doctor` and `Staff` with `built_in = 1` and their permission grants —
  `Tenant Admin` holds all four core permissions, `Doctor` and `Staff` hold
  `core.memberships.view` — and writes **no** `role_assignments` row: who may enter a
  practice is a membership in the landlord database (`ots:add-identity-membership`), and what
  they may do there is a role somebody has to assign. Each seeded role is audited as
  `tenant_role.created`, by role id, with its permissions in the context and never its name.
  Nothing re-seeds an existing practice: **a tenant created before this release has empty role
  tables**, and a re-seeding command is deliberately not built — whether a later change to a
  built-in role's permissions should reach existing practices is an open question for the task
  that first makes one.

If any step fails, the command exits non-zero, the tenant row **stays suspended and is
never deleted**, the rollback removes the MySQL account and any tables a half-finished
migration left, and `tenant.creation_failed` records the step and what was cleaned up. A
failure in the seeding step takes the seeded rows with those tables, which is what keeps
"every write is audited" true when the audit write is the thing that failed.

Two consequences are worth knowing before the first real tenant:

- **The empty database is left behind.** No application code may drop a tenant database:
  `DROP DATABASE` is refused on every guarded connection under every bypass purpose but the
  test harness's teardown of a throwaway `_testing` database (task T-A1, task T9b), and no
  code path deletes a tenant database (decision 0008). `ots:tenant-orphans` reports what is
  left (see **Orphan detection** below).
- **A failed creation spends its subdomain.** The row survives, the unique index holds, and
  subdomains are never reissued — so the next attempt needs a different subdomain. The error
  message says so. There is no resume path.

A failure at the very last step is the one exception to "failed means unusable": if the flip
to `active` cannot be written, the tenant is complete and working but still `suspended`.
Nothing is torn down, and a platform admin activates it with the state command in task T11.

### Orphan detection

```sh
php artisan ots:tenant-orphans
```

Reports what a failed or interrupted tenant creation left behind, and **repairs nothing**.
No `CREATE`, no `DROP`, no `GRANT`, no `ALTER`; no write to the `tenants` table, no state
change, no tenant made current, no MySQL account authenticated as. It compares the landlord
`tenants` table against what is actually on the server: three `SELECT`s against the MySQL
catalogue, one read of `tenants`, and — for one finding only — a read of the central audit
log.

| Option | What it does |
| --- | --- |
| `--json` | print one JSON document instead of the table |
| `--skip-accounts` | do not read the MySQL accounts at all; the account axis is reported as not checked |

| Exit code | When |
| --- | --- |
| `0` | the check completed and found nothing |
| `1` | the check completed and found at least one leftover |
| `2` | the check could not be completed, so neither of the above would be true: the `provisioning` connection is not configured, the catalogue could not be read, the migration repository table is not configured, or the MySQL accounts could not be read and `--skip-accounts` was not passed |

**Healthy**, for comparison, is: one `tenants` row, `active`, `database` and `db_username`
exactly the names the row's own id derives, that database present, the `migrations` table
inside it — every tenant OTS creates has one, because the migrator's repository is created
even though the tenant migration folder is empty — and the MySQL account present.

| Finding | What it means, and which failure leaves it |
| --- | --- |
| `placeholder_names` | a name column still holds a creation placeholder. Unreachable by design: both are replaced inside one landlord transaction. Reported because if it is ever seen, that invariant is broken |
| `name_mismatch` | the row's names are not the ones its own id derives. Unreachable by design — a hand-edited row, a restore, an import. Nothing else is checked for such a row |
| `suspended_incomplete` | a suspended row with something actually missing: any failure from the `database` step to the `migrations` step |
| `suspended_complete` | a suspended row with nothing missing: either a failure at the `activation` step or a practice suspended on purpose (decision 0008). See **the audit evidence** below |
| `row_without_database` | the `database` step failed, or a database was dropped by hand outside OTS |
| `row_without_account` | the `account` step failed, or the `grants` or `migrations` step failed and the rollback did drop the account |
| `partial_schema` | the database holds tables but not the migration repository: a `migrations` step whose rollback partly failed, or skipped a table it could not name safely |
| `empty_database` | the signature leftover: the `account` or `grants` step failed, or the `migrations` step failed and the rollback emptied the database |
| `database_without_row` | a tenant-named database no row claims. Not left by any creation path — the row is never deleted — so: a landlord database restored from a backup older than the server's databases, a row deleted by hand, or **a test run**, since every real-tenant test leaves one behind |
| `account_without_row` | a tenant-named MySQL account no row claims: a rollback whose `DROP USER` failed (it is best effort), or the same restored-landlord case |

**The audit evidence.** `suspended` is both the state a tenant is held in for the whole of
its creation and the state a platform admin moves a practice to for non-payment, and MySQL
cannot tell the two apart. So for `suspended_complete` the command looks for a
`tenant.creation_failed` entry for that tenant at the `activation` step and prints
`audit: activation`, `audit: none` or `audit: unreadable`. `none` is evidence and not
proof — the audit write on that path is itself tolerant of failure — and `unreadable` covers
both a missing audit table and a key reference this installation cannot resolve, which
fails closed by design (decision 0016). Nothing else from the entry is printed: the context
column is encrypted data.

**It reports only this environment's objects.** A database or an account is OTS's only if
it matches the tenant naming convention for the environment the command runs in:
`ots_t_<id>` everywhere, plus the `_testing` suffix in the `testing` environment only. So
`mysql`, `sys`, `ots_landlord`, `ots_testing`, the dead `ots_tenant_a_testing` and every
unrelated database fail the check and are never reported, counted or printed — and equally,
a run in production never reports a `_testing` leftover and a run under the test suite never
reports a production-shaped one. Each environment sees its own.

**Accounts are matched on the account name, not on the host.** A tenant row records
`db_username` and no host, the host being operator configuration
(`OTS_TENANT_DB_USER_HOST`). An account name that exists at more than one host therefore
counts as existing, and the host count is shown only for `account_without_row`, where it
reads "it exists at 2 hosts".

**It runs on the `provisioning` connection**, not the landlord one.
`information_schema.schemata` lists only the schemas the connected account has a privilege
on, and in production the landlord credential reaches the landlord database alone (decision
0002) — every tenant would be reported as missing. So this is an operator command on a box
that holds the provisioning credential, and that credential needs the `mysql.user` grant in
**The provisioning credential** above.

**No audit entry is written.** `AGENTS.md` rule 18 lists the actions that are audited and
rule 19 adds reads of patient data; this command does none of them, changes nothing, and
reads no tenant data. An entry per run would add rows to an append-only table for a command
an operator may put on a schedule. `ots:migrate-landlord-status`, the other read-only
command, writes none either.

**Output names a tenant by `id` and `subdomain`** and a leftover by its database or account
name, which is the only identity a leftover with no row has; decision 0015 lists both name
columns as plain infrastructure metadata. Each of those names is pattern checked on the way
out and printed as `(invalid name)` if it is not one OTS could have built, because a report
is read in a terminal. The practice name is never selected, `db_password` is never selected,
and a driver message is never rendered — failures go to the application log.

**Cleanup is not part of this.** Removing a leftover means dropping a database, which no
code path in OTS does (decision 0008). On a development machine use
`scripts/clean-test-databases.ps1` (see **Clearing them with the script** above); on a real
platform it is a human job with a proposal behind it.

### Tenant status

```sh
php artisan ots:tenant-status
```

One line per tenant: its state, whether its schema is current, and whether anything of
its is orphaned. This is "which tenants are behind", in the same report shape as the orphan
detector, and it **repairs nothing**: no `CREATE`, no `DROP`, no `GRANT`, no `ALTER`, no
write to the `tenants` table, no state change, no migration run, no audit entry, no tenant
left current.

| Option | What it does |
| --- | --- |
| `--tenant=` | one tenant, by id or subdomain, repeatable. Narrows what is printed, never what is checked |
| `--json` | print one JSON document instead of the table |
| `--skip-accounts` | do not read the MySQL accounts; the account axis is reported as not checked |
| `--skip-schema` | do not connect to any tenant database; the schema column is reported as not checked |

| Schema | What it means |
| --- | --- |
| `current` | every tenant migration on disk has run in that tenant's database |
| `behind (n)` | `n` migrations on disk have not run there. Run `ots:migrate-tenants` |
| `not migrated` | the database holds no `migrations` table, so nothing in it records what schema it is on. A creation that never reached its migration step leaves this |
| `unreachable` | that tenant's own MySQL account could not reach that tenant's own database. Nothing is inferred beyond saying so, and nothing is repaired |
| `not checked` | `--skip-schema` was passed. Never counted as `current` |

| Exit code | When |
| --- | --- |
| `0` | the run completed and found nothing to look at in what was checked |
| `1` | the run completed and something needs looking at: a tenant behind, not migrated or unreachable, an orphan finding, or — on a whole-platform run — a leftover with no tenant row |
| `2` | the run could not be completed: the tenant model is not the OTS one, `database.migrations` is not configured, `--tenant` matched nothing, the catalogue could not be read, or the MySQL accounts could not be read and `--skip-accounts` was not passed |

**What it prints, and what it will not.** A tenant by `id` and `subdomain`, its state, its
schema word, and the orphan finding keys for that tenant. Never the practice name (decision
0015), never the database name, never the MySQL account, never anything from `db_password` —
the list query does not select it — and never a driver message, which carries the statement
and its bindings. That is narrower than `ots:tenant-orphans`, which prints a database and an
account because for a leftover with no tenant row the name *is* the object. Here every line
has a tenant behind it, so **leftovers with no tenant row are counted in a footer line** that
points at `ots:tenant-orphans` for the names.

**`--tenant` narrows the answer, not the check.** Every tenant row is always classified,
because `database_without_row` means "no tenant row names this database" and deriving it from
a filtered list would report every unselected tenant's database as a leftover. What `--tenant`
changes is what is printed and what the exit code answers for: a narrowed run is not failed by
another practice's orphan, because a runbook step that asked about one tenant cannot be failed
by a different one. The footer still names the count, and says that it did not set the exit
code.

**Two reads per tenant, and why.** The list query selects five plain columns and never `name`
or `db_password`. The schema axis then loads the selected tenant's full row inside the loop,
the way the tenant-iteration helper does, for one reason: connecting to a tenant database
needs that tenant's `db_username` and `db_password` through the `TenantDatabasePassword` cast.
Nothing from that row is printed, logged or put in a message.

**It runs on the `provisioning` connection**, like `ots:tenant-orphans` and for the same
reason, and the account axis needs the same `mysql.user` grant — see **The provisioning
credential** above. The schema axis connects as each tenant's own MySQL account, which is why
a tenant whose grants are wrong comes out as `unreachable` rather than as up to date.

**It takes no migration lock.** The lock exists to stop two writers being inside one tenant
database at once, and this is not a writer. A report that could not be got while a long
migration run held the lock would be missing at the moment it is most wanted.

**Connect timeouts.** OTS configures no connect timeout for tenant connections, so the driver
default applies. A refused or denied connection fails immediately; only a host that never
answers waits for the driver default. Worst case is therefore (tenants whose host never
answers) × (driver default), so on a platform with many tenants on remote hosts use
`--skip-schema` or `--tenant` until a timeout is configured.

### Undoing a Phase 1 change

What an operator can and cannot undo. There is **no rollback command** for tenant
migrations: MySQL does not roll back DDL, and nothing in OTS runs `down()` across many
practice databases. The per-tenant rollback command belongs with the phase that ships the
first tenant migration.

| Mechanism | Can be undone | How | Cannot be undone |
| --- | --- | --- | --- |
| A failed tenant creation | partly, by the creation path itself | the rollback inside `CreateTenant` drops the MySQL account it made and empties the database it migrated, both best effort. Then `ots:tenant-status` or `ots:tenant-orphans` to see what is left | the tenant row (never deleted, left `suspended`), the id it consumed, the subdomain it spent (unique), and the **empty database** — no code path in OTS drops a tenant database (decision 0008) |
| A creation that failed only at its last step | yes | `suspended_complete` with `audit: activation` identifies it; `php artisan ots:set-tenant-state <id> active --reason=...` finishes it, running any pending migrations first | nothing |
| An interrupted or failed state change | nothing to undo | the state and its audit entry are written in one landlord transaction, so there is no partial change: an unreachable tenant, a failed migration, a lost lock, a vanished row and a concurrent change all leave the old state and exit non-zero | the DDL a failed migration had already applied inside that tenant database. `tenant.state_change_failed` says so |
| A state change that succeeded | yes, where the transition table above permits the reverse move | run `ots:set-tenant-state` the other way, with a new reason. Both entries stay in the central audit log | every move out of `exited`: decision 0008 gives an exited practice no access except the exit tools and describes no re-entry |
| A tenant migration run | no command | re-run `ots:migrate-tenants`: each tenant's own `migrations` table means a re-run picks up only what is pending there. `--step` on the original run records each migration in its own batch, which is what a future rollback would need | every applied DDL, and a single migration that failed half way — it is not recorded, so a re-run starts it from the top against a database that already holds half of it. A human job |
| A landlord migration run | yes | `php artisan ots:migrate-landlord-rollback` | whatever the migration's `down()` does not reverse |
| Leftovers from a test run | yes, on a development machine | `scripts/clean-test-databases.ps1` (see **Clearing them with the script** above) | nothing |

### Queues and tenants

A job's queue name carries its tenant (task T9). `AGENTS.md` rule 8 says queues are
tenant-scoped, and that is about the Redis list a job sits on, not only the tenant id inside
its payload:

| Work | Queue |
| --- | --- |
| dispatched while tenant 7 is current | `ots-t-7` |
| the same, with `->onQueue('high')` | `ots-t-7:high` |
| a job implementing `NotTenantAware` | `ots-central` |
| dispatched with no tenant current, not tenant-aware | `ots-central` |
| a tenant-aware job with no tenant current | **refused**, `TenantJobRefused` |

So two practices' jobs are two Redis lists, and `ots-t-7` is not a prefix of `ots-t-70`.

**Central code must opt out of tenancy.** `queues_are_tenant_aware_by_default` is on, so a
job that says nothing is tenant-aware, and dispatching one with no tenant current is refused
rather than quietly queued centrally. Anything central — a platform-admin job, queued mail
from the central sign-in, a queued listener on a central event — says so:

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Spatie\Multitenancy\Jobs\NotTenantAware;

// Central work: no tenant is current when this is dispatched, and the default is
// tenant-aware, so without NotTenantAware the dispatch is refused with
// TenantJobRefused. It goes to the central queue, `ots-central`.
final class SendPlatformAdminDigest implements ShouldQueue, NotTenantAware
{
    // ...
}
```

`config/multitenancy.php`'s `not_tenant_aware_jobs` is the escape hatch for a job inside a
dependency that cannot implement the interface. It is empty, and every entry in it is an
isolation exception to be argued for in review.

**A plain `queue:work` is central-only.** With no `--queue` it reads
`queue.connections.redis.queue`, which is `ots-central` whenever no tenant is current — so it
processes central jobs and **never** a tenant's. A tenant's queue needs the name:

```bash
php artisan queue:work --queue=ots-t-7
php artisan queue:work --queue=ots-t-7:high,ots-t-7
```

How workers are started across many tenants is an open item in `MASTERPLAN.md`: Laravel's
Redis queue polls a comma-separated `--queue=` list in order, so hundreds of practices mean
either hundreds of worker processes or a long list polled per job. Phase 1 starts no worker,
so nothing is blocked today.

`OpenTibbStack\Core\Tenancy\SwitchTenantQueue` is what keeps that configuration value in step
with the current tenant, and it **enforces nothing** — it exists for `queue:work` and for an
operator reading configuration. What actually keeps one practice's jobs off another's list is
the `ots-redis` driver, `OpenTibbStack\Core\Queue\OtsRedisQueue`, which composes every queue
name at the moment it is used and never reads the connection's baked-in default. It has to
work that way: `QueueManager` caches its connections and cannot purge one, so a value written
into configuration after a connection was resolved would be ignored by that connection.

**A job that cannot run as its own tenant fails and is recorded.** The gate in front of every
tenant-aware job asks four questions — is there a tenant in the payload, does that tenant
exist, does the queue the job arrived on agree with the payload, does the tenant's state
permit background work — and any one of them refuses the job. A refusal marks the job failed
(so it reaches `failed_jobs` and fires `JobFailed`), writes a `tenant.job_refused` audit entry
naming the reason, and throws. Nothing runs as the central side and nothing runs as another
tenant. `suspended` and `exited` do not permit background work, which is MASTERPLAN's "In
`suspended`, login, API and scheduled jobs are all refused"; `active` and `read-only` do.

**A job's arguments are record ids, never personal or clinical data.** `queue.failed.database`
resolves to the landlord connection, so a failed job's payload is stored in the central
database, which every tenant's request-serving credential can read (`AGENTS.md` rules 8 and
11). A job therefore takes an id and reads the record on the tenant connection once it is
running. Where `failed_jobs` itself should live is an open item in `MASTERPLAN.md` for the
first phase that queues work over patient records.

### Running work for every tenant

A command that works on tenant data extends
`OpenTibbStack\Core\Console\RunsForEachTenantCommand`:

```php
protected $signature = 'ots:example
    {--tenant=* : One tenant, by id or subdomain. Repeatable. Selects that tenant whatever its state}
    {--state=* : Run on these states instead of the default}
    {--stop-on-failure : Stop at the first tenant that fails instead of continuing}';

public function handle(): int
{
    return $this->runForEachTenant(function (Tenant $tenant): void {
        // Runs with $tenant current.
    });
}
```

Each tenant is made current in turn and forgotten afterwards **even when the work throws**;
one tenant's failure is reported and does not stop the others; the run exits non-zero if any
tenant failed; and no landlord cursor is held open while the work runs. By default it covers
the states that permit background work — `active` and `read-only` — which is the same list the
queue gate enforces, from `OpenTibbStack\Core\Tenancy\TenantWorkStates`, so a scheduled run
and a queued job can never disagree about a state. `--tenant` selects a tenant whatever its
state, and a `--tenant` value that matches nothing refuses the whole run.

Selection is `OpenTibbStack\Core\Tenancy\TenantSelection`, which is `ots:migrate-tenants`'s own
task T3a logic extracted, so there is one answer to "which tenants" on the platform.
Iteration is `OpenTibbStack\Core\Tenancy\TenantIteration`. Both are core internals today;
publishing them so a module can obey `AGENTS.md` rule 7 is a Phase 6 open item.

`routes/console.php` carries the example of registering such a command on the scheduler, and
schedules nothing: Phase 1 has no per-tenant scheduled work.

### Tenant states, and what each one permits

Four states (decision 0008): `active`, `read-only`, `suspended`, `exited`. Data is kept in
every one of them, and no code path deletes a tenant database.

| | web and API read | web and API write | login | queued job | scheduled or per-tenant run | raw statement |
| --- | --- | --- | --- | --- | --- | --- |
| `active` | served | served | reaches the handler | runs | selected | permitted |
| `read-only` | served | **403**, nothing written | reaches the handler | runs, its writes refused | selected | **refused** |
| `suspended` | **503** notice page | 503 | never reaches the handler | **refused before it starts** | not selected | refused |
| `exited` | **404** neutral page | 404 | never reaches the handler | refused before it starts | not selected | refused |

Two pieces of code enforce that, and neither is something a route, an action, a job or a
command has to ask for:

- **The request half** is `OpenTibbStack\Core\Tenancy\ResolveTenant`, the same global host
  gate that refuses an unknown host. It answers before routing, before the session starts and
  before CSRF, so a suspended practice never reaches a route and never gets a session or a
  cookie. The notice page names nothing: no practice name (decision 0015), no platform name,
  no link.
- **The write half** is `OpenTibbStack\Core\Tenancy\TenantWriteGate`, which sits on
  `Connection::beforeExecuting` for the `tenant` connection. Every Eloquent save, query-builder
  write, schema change and raw statement passes it, from any path at all — **a write path that
  never heard of the gate is still refused**, which is what decision 0008's "enforced on the
  server for every write path" asks for. A refused write throws
  `OpenTibbStack\Core\Exceptions\TenantWriteRefused`; `bootstrap/app.php` renders it as a 403,
  HTML or JSON.

Which states permit what comes from `OpenTibbStack\Core\Tenancy\TenantWorkStates` and from
nowhere else: `permitsBackgroundWork()` for the queue gate and the scheduled selector,
`permitsWrites()` for the write gate. There is no second list of states anywhere.

**What a read-only practice can still write**, because none of it is tenant data: its session,
its cache entries, its queued job payloads and the migration lock (all in Redis, all
tenant-prefixed); the central audit log; its own tenant row, so a platform admin can move it
out of read-only again; and a `failed_jobs` row, which is how a refused write becomes visible.

**One audit entry per unit of work.** A refused write writes one `tenant.write_refused` entry
per request, per job, or per tenant's turn in a per-tenant command — not one per attempt, so a
client hammering a read-only practice cannot flood the landlord audit table. Every refusal is
still logged.

**The writes a non-active tenant still accepts** are its own schema migration and, during
creation, the seeding of its built-in roles. Each runs through a maintenance window of its own,
and only one class may open each: `OpenTibbStack\Core\Tenancy\TenantMigrations` for the schema
window and `OpenTibbStack\Core\Tenancy\SeedTenantDefaults` for the seeding window
(`tests/Architecture/TenantMaintenanceAllowlistTest.php` fails if another caller appears).
The schema window exists because two ordinary jobs run inside such a tenant: `CreateTenant`
migrates a tenant while its row is still `suspended`, and `ots:migrate-tenants` covers
`read-only` tenants by default.

**The seeding window** (decision 0019) permits one verb into two tables: a plain
`INSERT ... VALUES` into `roles` or `role_permissions`, with no modifier between `INSERT` and
`INTO`, no schema qualifier on the target, no `SELECT` at any depth and no `ON DUPLICATE KEY
UPDATE`. Not `role_assignments`: seeding creates the built-in roles and their permissions and
**no users**. No DDL, no DELETE, no UPDATE. **The two windows permit disjoint sets**, so the
schema window still refuses a role-table INSERT and the seeding window still refuses every
schema change; neither purpose can do the other's job. The table list lives in the gate, in
core, and growing it needs a new decision.

The schema window lets a reviewed tenant migration create, alter, rename or drop schema inside a
tenant whose state refuses every other write. It is platform maintenance on a practice's
database while that practice cannot write to it, so **what runs inside it is only as safe as
the migration being run**. It is not an off-switch: inside it the gate still refuses UPDATE,
every verb a migration does not need, a multi-statement string, an INSERT whose target is any
table but the migrator's own, and every DELETE but the plain single-table form against that
table (`DELETE [LOW_PRIORITY|QUICK|IGNORE] FROM migrations …` — a multi-table DELETE names its
targets *before* `FROM`, so it is refused whatever `FROM` says). It adds nothing at all for an
active tenant, which the gate never restricts. So a migration that backfills data with an UPDATE succeeds on an active
tenant and is refused on a read-only one; run it before the state changes, or ask a platform
admin to move the tenant back.

Phase 1 ships no login screen and no API, so what the table above proves for those two columns
is that the global gate answers before any handler is entered. The real login refusal lands
with the sign-in screen in Phase 2 and the real API refusal with API v1 in Phase 6.

### Changing a tenant's state

One command, and a reason is required (decision 0008: "state changes need a reason and are
audited centrally"):

```powershell
# Named by id or by subdomain. The reason is prompted for when you leave --reason off.
php artisan ots:set-tenant-state northside read-only

# For automation. Note that --reason is written to your shell history and is
# visible in the process list while the command runs, so the prompt is preferred.
php artisan ots:set-tenant-state 42 suspended --reason="non-payment, ticket OTS-17"
```

`--force` skips the production confirmation prompt and nothing else — the same option, with
the same meaning, that `ots:migrate-tenants` and `ots:migrate-landlord` have. It is not a way
round the reason and not a way round the schema check below.

**Which moves exist.** Decision 0008 names three: `active` → `read-only`, then `read-only` →
`suspended` (the non-payment path, read-only first so a practice is never cut off from patient
records without warning), and `read-only` → `exited` (the exit path, after the archive
handover). The three moves back — `read-only` → `active`, `suspended` → `read-only` and
`suspended` → `active` — are a **task T11 build choice**, not something decision 0008 says, and
a MASTERPLAN open item hands ratification to Max before the Phase 5 platform-admin screens.
Every move out of `exited` is refused: decision 0008 gives an exited practice no access except
the exit tools and describes no re-entry.

| | → active | → read-only | → suspended | → exited |
| --- | --- | --- | --- | --- |
| `active` | — | yes (0008) | no | no |
| `read-only` | yes (T11) | — | yes (0008) | yes (0008) |
| `suspended` | yes (T11), migrates | yes (T11), migrates | — | no |
| `exited` | no | no | no | — |

That table **fixes the order the states are passed through**: `suspended` and `exited` are
reached from `read-only` and from nowhere else. It does **not** limit how quickly an operator
passes through that order — two runs of the command take a practice from `active` to
`suspended` in seconds, and nothing here prevents that. `OpenTibbStack\Core\Tenancy\TenantStateTransitions`
is the one place the table lives.

**A resumed tenant is migrated before anything is admitted for it.** `ots:migrate-tenants`
covers active and read-only tenants by default, so a tenant that has been suspended can be
behind on schema when it comes back. The command therefore runs that tenant's pending
migrations **while its row still holds the state it is leaving**, through the T10 maintenance
window, and writes the new state last. Writing the state is the only thing that admits work:
a request is admitted by `ResolveTenant` after `SubdomainTenantFinder` reads the row, a job by
`TenantJobGate` after `MakeQueueTenantAware` loads it per job, and a scheduled turn by
`TenantSelection`. None of the three caches the row, so there is no interval in which the state
serves work and the schema is behind.

The rule for which moves migrate is one derived predicate and no list of states: the tenant is
leaving a state that admits no work for one that does. So `suspended → read-only` and
`suspended → active` migrate, and `active → read-only` does not — that tenant is still serving
requests, and running DDL on a live practice's database as a side effect of restricting its
writes is not something an operator asked for.

**The lock.** Every state change holds `ots:lock:migrate-tenants`, the same platform-wide key
`ots:migrate-tenants` holds, so a resume and a migration run are never inside one tenant
database at once. There is no flag to run without it. One tenant is one unit of work and the
lock is refreshed *between* units, never during one, so a tenant migration slower than the
whole lock TTL loses the lock while it is still running: ownership is re-checked after the
migration and before the state is written, and a run that can no longer prove it was alone
leaves the state alone and exits non-zero. A platform with a very slow tenant migration raises
`OTS_MIGRATION_LOCK_TTL` before deploying it — for a resume exactly as for
`ots:migrate-tenants`.

**When it fails, the state is what it was.** The state and its audit entry are written in one
landlord transaction, so there is no partial change. A tenant that cannot be reached, a
migration that failed, a lost lock, a row that went, or a state something else changed
meanwhile all leave the old state in place and exit non-zero. Nothing is repaired: no database
is created, no account is created, no grant is issued. What a failed migration had already done
to that one tenant database is still there — MySQL does not roll back schema changes — and the
command says so.

**What is audited.** `tenant.state_changed`, inside the same transaction as the change. A move
that migrates also writes `tenant.state_change_started` and commits it *before* the migration,
because the schema change is in a tenant database and the entry is in the landlord database —
two connections, two transactions, so no single transaction can carry both. A refusal that got
as far as attempting something writes `tenant.state_change_failed`. A refusal that attempted
nothing — the two states are not a transition, or another run holds the lock — writes nothing,
because nothing happened to record. Every entry carries the tenant id, the old state, the new
state and the operator's reason in the encrypted `reason` column, and none of them carries the
practice name (decision 0015).

**The reason is never printed back,** and the prompt happens before the lock is taken. A reason
can hold anything a human types, so it is stored encrypted and does not go to a terminal or
into an exception message; and a lock held while a terminal waits for a person is a lock that
blocks every other app server for as long as that person takes.

### What is not wired yet

| Config key | State after T9 | Lands in |
| --- | --- | --- |
| `switch_tenant_tasks` | four tasks: the database connection, the cache, the session, the queue | file storage in Phase 7 |

The file storage path does not yet follow a tenant. It lands with the task that can also
prove isolation for it (`AGENTS.md` rules 7 to 9), and until then it is a pending surface in
the isolation harness with a witness asserting that it really is unwired — so wiring it
without an isolation test fails the suite (see **The tenant isolation harness** above). The
per-tenant encryption key and the in-memory search index are pending surfaces too, and arrive
in Phase 3.

Spatie's own `DomainTenantFinder`, `PrefixCacheTask`, `SwitchTenantDatabaseTask` and
`SwitchRouteCacheTask` are not used: the finder matches a `domain` column against the whole
host where OTS resolves a subdomain, and the database task sets only the database name, not
the per-tenant MySQL user. Every key in `config/multitenancy.php` carries a comment saying
which it is and why.

All tenancy code lives under `OpenTibbStack\Core\Tenancy`, which is the one namespace
exempt from the `ots.landlordTenantMix` architecture rule (decision 0014 section 5): it
is the code that holds a landlord tenant record and a tenant model together. The
exemption is a namespace prefix, so classes added below it are covered and nothing
outside it is.

## Identities

One person is one row in the landlord `identities` table, for the whole platform
(decision 0004). That row holds a login, a credential and an account type; which practices
the person may enter is a membership row beside it, and what they may *do* inside one is
held in that practice's own database (decision 0018).

### Creating an identity

```bash
php artisan ots:create-identity practice-user
```

The account type is the one argument, and it is required. The four are `platform-admin`,
`practice-user`, `patient` and `third-party` — hyphenated, as the column stores them, not
spaced as the prose writes them. Anything else is refused with the four listed, and nothing
is created.

**The email address is prompted for, never passed as an argument.** `identities.email` is
classified `encrypted + searchable` (decision 0017), and a command-line value is written to
the shell history file and is visible in the process list to every account on the machine.
So the command asks for it, and refuses to run under `--no-interaction` — the same trade
`ots:create-tenant` makes for the practice name.

**What is printed.** The new identity's `id` and its account type. **Never the address**, in
a success line or in a refusal: a terminal is scrollback and CI output, which is the kind of
place `AGENTS.md` rule 11 names. A duplicate is reported by the existing row's `id`, and the
only measurement ever shown about a refused address is its length.

**What is audited.** `identity.created`, inside the same landlord transaction as the insert,
so neither lands without the other: an audit entry that cannot be written takes the identity
with it. A refusal that reached the database writes `identity.create_refused`, outside the
transaction that has just rolled back. A refusal that reached nothing — an address that
failed the checks below, an account type that does not exist — writes nothing, because
nothing happened to record. No entry carries an address in any column, encrypted or plain:
`subject_id` is the row id, `tenant_id` is null because an identity belongs to the platform
and not to a practice, and the context holds the account type and the fixed slug `none` for
the credential.

**What an address must be.** Checked before anything is written, in this order, because each
check protects the one after it:

| Refused | Why it is checked where it is |
| --- | --- |
| not valid UTF-8 | `mb_strtolower()` substitutes bytes rather than failing, so normalising first would store an address nobody typed |
| any whitespace or control character | `trim()` strips ASCII whitespace only: U+00A0, U+3000 and the zero-width characters survive it and are invisible in a terminal, which under a unique index is a second account for one person |
| longer than 254 characters | the column, and RFC 5321's limit on a forward path. Counted *after* normalisation, because lowercasing can change the count |
| not the shape of an email address | `FILTER_VALIDATE_EMAIL`, which is what Laravel's own `email` rule uses |

Surrounding ASCII whitespace is trimmed rather than refused, and the address is folded to
lower case. Dots and `+tags` are **not** folded: they are one provider's routing convention,
and folding them would merge two people onto one account (decision 0017).

**ASCII addresses only, in Phase 2.** `FILTER_VALIDATE_EMAIL` knows nothing of SMTPUTF8 or
punycode, so an internationalised local part (`müller@example.test`) or an internationalised
domain in its Unicode form is refused. This is a recorded limit and not a defect: a practice
whose staff hold such addresses cannot be given accounts under their real address yet.
Lifting it means punycode conversion or a validator of our own, and both change what the
Phase 3 keyed hash folds, which is decision 0017's territory.

**No password, and no sign-in.** Every identity is created with a null password, which the
column is nullable for: an account that has been invited but has not set one is
unauthenticatable by password, and that is the correct state. Central sign-in is task T9,
and so is the only path that may give an existing identity a first password. Until then an
identity created here cannot sign in, because there is nothing to sign in to.

**The account type is set once.** It is written with the row and never changed. The model
refuses a change on its `updating` event and again in `performUpdate()`, which also covers
`saveQuietly()` and `updateQuietly()` — those run inside `withoutEvents()` and reach no
event. A query-builder `UPDATE` is not covered: `identities` is not a protected table and
there is no MySQL grant to lean on until decision 0007's narrower application account arrives
in Phase 4. Changing an account type is a privilege change in substance (decision 0004) and
needs its own audit action, its own re-authentication and a decision about the records the
old type reached, none of which exist in Phase 2.

### Adding a membership

```bash
php artisan ots:add-identity-membership alpha 4
php artisan ots:add-identity-membership alpha      # asks for the email address instead
```

A membership says that one identity may enter one practice. It does **not** say what they
may do there: roles and permissions live in that practice's own database (decision 0018), and
this command grants none. Account type decides how someone signs in, role decides what they
can do, and neither is a shortcut for the other (decision 0004).

The tenant is the first argument and is resolved through the same selector every per-tenant
command uses: `id` or `subdomain` and nothing else, whatever its state. The practice name is
never matched and never printed (decision 0015).

**The identity is named by id, or by a prompted email address.** The second argument is an
`id`. Omit it and the command asks for the address instead, because `identities.email` is
classified `encrypted + searchable` (decision 0017) and a command-line value is written to the
shell history and is visible in the process list. The address runs the same checks, in the
same order, that `ots:create-identity` runs, from the same pure function, and is never echoed
back. Only the prompt path needs an interactive terminal: a run that passes the identity id
works under `--no-interaction`, which is what automation and a runbook use. (The argument
order is `tenant` then `identity` because Symfony refuses a required argument declared after
an optional one.)

**Which practices may be given a new member.** `active` and `read-only` only. A practice in
read-only is never cut off from its own records (decision 0008) and somebody has to be able to
read them. `suspended` is a notice page with no logins and `exited` admits nothing but the
platform admin's exit tools, so both are refused.

**The state is read under a row lock, inside the transaction.** The command resolves a tenant,
may then prompt for an address, and only then opens the transaction — so another operator can
have suspended that practice in between. The writer reads the tenant's row again by id with
`FOR UPDATE` and decides from that read: nothing the command read earlier decides anything. A
row that has been deleted in the meantime is refused as `tenant_absent`.

**What is printed.** The membership id, the identity id, the tenant id and its subdomain.
**Never the address**, in a success line or in a refusal. A duplicate pair is reported by the
existing membership's `id`; an identity that does not exist is reported by the id that was
asked for, and on the prompt path by nothing at all.

**No pre-check.** A duplicate pair is refused by the unique index over
`(identity_id, tenant_id)` and a missing identity by the foreign key, both after the attempt
rather than by a read before it — the reading `ots:create-identity` gives. The two are told
apart by the driver error number (1062 against 1452), never by the SQLSTATE, which is 23000
for both. Because the tenant row has been read and locked inside the same transaction, a 1452
can only be the identity side of the row.

**What is audited.** `identity_membership.added`, inside the same landlord transaction as the
insert, so neither lands without the other. Every refusal that got as far as a lookup or an
attempt writes `identity_membership.add_refused`, outside the transaction that has just rolled
back and tolerating its own failure; one that reached nothing — an unknown tenant, an argument
that is not an id, an address that failed the checks, a non-interactive run with no identity
argument — writes nothing, because nothing happened to record. `subject_id` is the membership
row id, null on a refusal; `tenant_id` is the tenant, because unlike an identity a membership
*is* about one practice; the context carries the identity id and, on a refusal, one of
`duplicate_membership`, `identity_absent`, `tenant_absent`, `tenant_state` or `write_failed`.
No entry carries an address in any column, encrypted or plain.

### Setting a password

```bash
php artisan ots:set-identity-password 12
```

An identity created by `ots:create-identity` has **no password**: the column is null and the
account cannot sign in. This is the command that gives it one, and there is no other way —
there is no self-service password reset in OTS (see "No password reset", below).

**The identity is named by its id**, which is what `ots:create-identity` prints. An id is safe in
a shell history file and in a process list; an address is not (decision 0017), so this command
never handles one.

**The password is prompted for twice and is never an argument.** Hidden input is not optional: if
the terminal cannot hide the response the command fails rather than falling back to an echoing
prompt. On Windows, Symfony hides it by running
`vendor/symfony/console/Resources/bin/hiddeninput.exe`; elsewhere it uses `stty -echo`.
Like `ots:create-identity`, it refuses to run under `--no-interaction`.

**What a password must be.** Two rules, and deliberately only two:

| Refused | Why |
| --- | --- |
| fewer than 12 characters | the floor. Composition rules, a breach check and reuse are deliverable 14 and are not invented here |
| more than 72 bytes | bcrypt compares the first 72 bytes and ignores the rest, so a longer passphrase would be silently shortened. Laravel only refuses this when `hashing.bcrypt.limit` is set, and it is not |
| a NUL byte | `password_hash()` throws a `ValueError` on one, which Laravel rethrows as "Bcrypt hashing not supported." — a sentence that sends an operator looking for a broken PHP build. Measured in `tests/Feature/Identity/NulByteHashingTest.php` |
| invalid UTF-8 | the value cannot be rendered, compared or retyped reliably |

The value is **never trimmed**: leading and trailing spaces are characters, and folding them
would store something the person did not choose.

**What is printed.** The identity's id. Never the password, never the hash, never the address, and
never whether the account already had a password. A length refusal reports the measurement — "is 9
characters" — and nothing else.

**What is audited.** `identity.password_set`, inside the same landlord transaction as the update, so
neither lands without the other. `subject_id` is the row id, `tenant_id` is null, and the context
says only `{"credential":"set"}`. Replacing an existing password is permitted and is audited
identically: the entry does not say whether it replaced one, because that is a fact about somebody's
credential and no screen needs it.

**It ends every sign-in that is half finished** (task T14). The same transaction raises the account's
credential version, which refuses every pending second-factor session opened before this moment —
see "The credential version" below. It also deletes an **unconfirmed** authenticator enrolment and
audits that as `identity.totp_enrolment_discarded`, because whoever held the old password may have
been the one that secret was shown to. A **confirmed** factor is untouched: removing one is
`ots:reset-identity-factors`.

### No password reset

There is none, and no Phase 2 deliverable asks for one — deliverable 14 names password *rules*, not
reset. A self-service reset needs a configured mailer, a token table, its own audit actions and a
decision about whether a reset may bypass MFA. Throttling it no longer needs building: task T18 ships
one wait ladder per account and a reset flow charges that rather than adding its own. Until one exists,
an operator resets a password with the command above.

Task T9 removed the stock `passwords` broker from `config/auth.php` along with it: it named a
`password_reset_tokens` table that no migration creates, so the first caller of
`Password::broker()` would have met a missing table rather than "OTS has no reset flow".

### What is not built yet

No membership removal, no account-type change, no suspension and no password reset. Time-based
codes arrived with task T12, passkeys with task T13 and recovery codes with task T14 — see the
sections below — and task T14 also ships the sign-in itself and
`ots:reset-identity-factors`, which is the only way to take a factor off an account. Both
foreign keys on `identity_tenant` restrict on delete, so nothing can quietly remove the record of
who had access: what happens to that record when a practice is deleted is a question Phase 8
answers in writing. Per-tenant suspension is task T15 and adds a column to the membership row
rather than deleting it.

## Signing in

Central sign-in on the central host (Phase 2 deliverable 3, decision 0004, task T9).

| Route | Declares | What it does |
| --- | --- | --- |
| `GET /sign-in` | `ots.central:guest` | the form |
| `POST /sign-in` | `ots.central:guest` | one attempt |
| `POST /sign-out` | `ots.central:guest` | ends the session |

`ots.central:guest` is the central host rule with the identity requirement lifted. `ots.public`
could not carry it: that declaration enforces nothing at all, including no host rule, so the screen
would also answer on every practice subdomain. The alias takes no argument or the one argument
`guest`; anything else is refused by the check command and at runtime.

### Nobody is signed in yet

A correct password does **not** sign anybody in. MFA is mandatory for practice users and platform
admins from the first sign-in (deliverable 5, no grace period and no toggle) and it arrives with
tasks T12 to T14, so this task stops exactly where the second factor would start: the session is
left holding "password verified, second factor pending", `$request->user()` stays null, and every
access rule still refuses. No route reads that state, because no route accepts it.

This is why there is no new enforcement surface. The alternative — signing somebody in and then
adding a check that refuses every screen until MFA is verified — puts the window between the two at
the centre of the attack, and `actingAs` in a test would not set the flag.

### Who may sign in

`practice-user` and `platform-admin`. `patient` and `third-party` accounts are created from Phase 2
but get their screens in Phase 9, and are refused here — with the identical answer, so that the
refusal does not confirm the address holds an account.

### Every refusal looks and costs the same

Five things refuse a sign-in: an address no account holds, a wrong password, an account whose
password is still null, a stored value that is not a bcrypt hash at all, and an account type that
may not sign in. Task T15 adds suspension.

All five answer **one sentence, one status, the same bytes**, and all five cost **exactly one hash
comparison** — a real hash when there is one, and a cached dummy hash when there is not. Without
that, the time a refusal takes says which addresses hold accounts, which for a specialist practice
is close to a patient list.

The dummy hash lives in the cache, keyed by the hashing driver and cost, and is computed once. It is
a hash of a random string nothing records, so it is a credential for nothing. If the cache is
unreachable, the attempt computes one and costs two hashes: a timing difference during a Redis
outage is better than refusing every sign-in.

No timing assertion is made in the test suite — a wall-clock comparison is flaky, and a flaky test
of a security property gets muted. What is asserted is the number of bcrypt operations.

### What is audited, and what is not

`identity.password_verified` when a password is accepted, and `identity.signed_out`. Both name the
identity by `subject_id` with `tenant_id` null, and no address reaches any column.

**A refused attempt writes nothing of its own.** Decision 0007 does not require auditing a refusal and
`AGENTS.md` rule 18 lists a login rather than a refused one, while an unauthenticated POST that
appends to an append-only table — with no way to prune it by design — is an unbounded growth path
reachable by anyone who can reach this host. Task T18 wrote the bounded record it owed, and the bound
is the shape of the record rather than a limit applied afterwards: one entry when a **wait** starts or
grows, never one per attempt, and none at all for an address that holds no account. See "Login
protection" below.

**An audit write can fail the sign-in.** The entry is written before the pending state is stored, so
a landlord database that cannot be written leaves the session untouched and the person is told the
platform is unavailable — never that their details were wrong, which would be a lie and would send
them to retype a correct password.

### The session cookie is host-only

`SESSION_DOMAIN` must be **unset**. A cookie scoped to a domain is sent to every practice subdomain
under it, and the central session is cross-practice by nature. OTS refuses to boot when the value is
set, and an empty value (`SESSION_DOMAIN=`) is refused too: "unset" and "set to nothing" are
different statements and only one of them asks for the default.

`session.http_only` is true. `session.same_site` must be `lax` and `session.secure` must be true
outside `local` and `testing`; both are refused at boot from task T17 — see "Cookie flags, refused at
boot" under "Session lifetime".

## The second factor: time-based codes

Time-based one-time passwords (Phase 2 deliverable 5, decision 0020, task T12). Mandatory for
practice users and platform admins, which are the only two account types that may sign in at all.

| Route | Declares | What it does |
| --- | --- | --- |
| `GET /sign-in/totp/enrol` | `ots.central:pending` | shows the setup key, once |
| `POST /sign-in/totp/enrol` | `ots.central:pending` | finishes setup with one code |
| `GET /sign-in/totp` | `ots.central:pending` | the code form |
| `POST /sign-in/totp` | `ots.central:pending` | checks one code |

`ots.central:pending` is the central host rule admitting a session that holds a verified password
and nothing further. `ots.central:guest` would have served these to every stranger who can reach
the host, and the bare `ots.central` asks for an identity that nothing creates before task T14.

### Still nobody is signed in

An accepted code does **not** sign anybody in. There is no `Auth::login()` anywhere in task T9 or
task T12: an accepted code marks the session `ots.second_factor_at` beside T9's
`ots.pending_identity`, and that is all. Task T14 is the task that reads both marks and calls the
guard, so `$request->user()` is still null and every access rule still refuses.

### The parameters are fixed, and why

SHA1, six digits, a thirty-second step, and the previous and next step accepted. Not a preference:
several widely deployed authenticator apps ignore the `algorithm` and `digits` parameters of the
Key URI format, so any other choice produces an app that silently generates codes the server
rejects. The one-step window is RFC 6238 section 5.2's recommendation and covers ordinary device
clock drift. They are constants, not configuration — a deployment that could change the digit count
could lock every enrolled authenticator on the platform out at once.

The secret is 20 bytes from `random_bytes()`, which is 160 bits, Base32 encoded with no padding —
32 characters with nothing left over. It is stored encrypted through
`OpenTibbStack\Core\Casts\EncryptedText` with a `key_ref` column naming the key that wrote it; a
plain secret would mean one landlord dump yields a working second factor for every staff account on
the platform. Phase 3 deliverable 11 re-wraps the column onto the platform key.

`OpenTibbStack\Core\Encryption\Totp` is the one class in OTS that calls `hash_hmac()`, on the
`allowIn` path that was already in `phpstan-disallowed.neon`. Decision 0020 section 2 records why
that is not an exception to `AGENTS.md` rule 14: a time-based code encrypts nothing, decrypts
nothing and touches no key hierarchy. It is checked against RFC 6238 Appendix B's own test vectors.

### The QR image

The setup page shows the provisioning URI three ways: as a QR image, as the setup key in text
grouped in fours, and as the `otpauth://` URI itself. Decision 0020 section 2 left the image to a
separate approval under `AGENTS.md` rule 4, because it needs a library;
[`bacon/bacon-qr-code`](https://github.com/Bacon/BaconQrCode) ^3.1 (BSD-2-Clause) was approved on
2026-12-28 and task T12a is what draws with it.

**One class may name it.** `OpenTibbStack\Core\Identity\EnrolmentQrCode`, pinned by
`tests/Architecture/QrLibraryBoundaryTest.php` in the shape the WebAuthn boundary set. It uses the
package's **encoder only** — the part that is the QR specification — at error correction level `M`,
and none of its renderers, writers or image back ends, which are banned by the same test: those
reach for `ext-gd`, `ext-imagick` and a font loader, and the SVG one emits markup this repository
has not read.

**What crosses the boundary is data, not markup.** `beginEnrolment()` returns
`array{secret, uri, qr}`, where `qr` is `array{size: int, path: string}`: `size` is the matrix width
plus a four-module quiet zone on every side, which is the SVG `viewBox` extent in module units, and
`path` is path data holding nothing but digits, spaces, minus signs and the letters `M`, `h`, `v`
and `z` — one rectangle per run of touching dark modules in a row rather than one per module. The
Blade template renders both with ordinary escaped output: there is no raw Blade output on the page,
no data URI, no script and no request to another address. The image is drawn **after** the
transaction that shows the secret has committed, so encoding never sits inside a lock on an identity
row.

**`qr` is a credential, on the same terms as the secret.** It is the provisioning URI, so a
photograph of it enrols an authenticator app. It is never logged and never put in a message, and
every response carrying the setup key, the URI or the image sends `Cache-Control: no-store`.

**An image that cannot be made is an absent image.** `EnrolmentQrCode` never throws: any failure
answers null, the page then reads exactly as it did before this task — "Add this account to an
authenticator app" over the setup key and the URI — and the enrolment still finishes. What is
reported is the **class** of what went wrong and nothing else, because the package's own exception
messages quote the content they failed on, which here is the URI and therefore the secret
(`AGENTS.md` rule 11).

**Pest cannot scan the image.** The suite proves that the path draws the encoder's matrix module for
module, that it holds only the allowed characters, that the same URI gives the same picture and a
different secret a different one, and that no other page in the flow carries one. That a phone reads
it and enrols the right account is checked by hand, with a phone and a real authenticator app.

The URI's label is `identity:<id>` and never an email address. Rule 11 bans personal data in URLs,
and a provisioning URI is a URL — now also one encoded into a picture. The cost is a less readable
entry in the person's app.

### A code is used once

The last accepted time step is stored, and a new one is written with
`WHERE last_step IS NULL OR last_step < :step`; the attempt is accepted only when exactly one row
was affected. A `SELECT` then an `UPDATE` would let two concurrent POSTs carrying the same code both
pass. `<` and not `!=`, so a code from an earlier step cannot be replayed after a later one is
accepted.

One consequence worth knowing: **finishing setup spends that step**, so the very same code cannot
then be used to sign in. The next code can.

`identity_totp` is not a protected table in `StatementPolicy` and there is no narrower MySQL grant
until Phase 4, so a hand-written `UPDATE` can move `last_step` backwards and un-spend a code.
`TotpReplayTest` asserts that as a gap rather than claiming otherwise.

### Every refusal looks and costs the same

Five things refuse a code: no factor enrolled, a factor whose setup was never finished, a submitted
value that is not six ASCII digits, a wrong code, and a correct code that has already been used.

All five answer **one sentence, one status, the same bytes**, and all five cost **exactly three
HMAC-SHA1 computations and three `hash_equals()` comparisons** — against the real secret when there
is a usable one, and against a fresh dummy secret when there is not. The loop over the three steps
has no early return, so a code matching at the previous step costs what one matching at the next
step costs. A value that is not six digits is compared as an empty string, which cannot accidentally
match; a random six-digit placeholder could, about three times in a million.

Unlike the sign-in dummy hash, the dummy secret is not cached and needs no cache: HMAC-SHA1 over
eight bytes is not the cost bcrypt is.

**No timing assertion is made in the test suite** — a wall-clock comparison is flaky, and a flaky
test of a security property gets muted. What is asserted is the count of code computations and that
the factor row is read exactly once per attempt.

ASCII spaces are stripped from the submitted code first, because an app shows `123 456` and a person
copies what they see. Nothing else is stripped: a hyphen, a non-breaking space or a Unicode digit is
not six ASCII digits and is refused.

### The pending window is ten minutes

Task T9 recorded `ots.pending_at` and enforced nothing. Task T12 enforces it, in
`PendingSecondFactor` and nowhere else, so task T13's passkey screens inherit it: ten minutes after
the password was accepted, the second-factor screens answer exactly as they do for somebody who
never typed a password. Measured from the password and not from the last request, because an
activity-based window would let somebody hold the code screen open by guessing. How many guesses it may
make inside the window is task T18's wait ladder, which is a different bound and not a replacement for
this one. Session security is deliverable 13 (task T17), which replaces the constant with a configured
timeout.

### What is audited, and what is not

`identity.totp_enrolled` when setup is finished, and `identity.totp_verified` when a code is
accepted at sign-in. Both name the identity by `subject_id` with `tenant_id` null, the context says
only `{"second_factor":"totp"}`, and no secret, no code and no address reaches any column. Both are
written inside the same landlord transaction as the row change, so neither lands without the other —
an enrolment that cannot be audited does not happen, and the step is not spent.

**Showing a setup key is not audited.** Nothing is usable until a code finishes setup, and an entry
per page view would append a row to an append-only table every time somebody reloaded.

**A refused code writes nothing.** Same reasoning as a refused password, and more pressing: guessing
a six-digit code is high volume by nature. Task T18 owns the failed-attempt record together with the
rate limit that makes it bounded.

### What is not built

**It is not enforced.** A practice user with no second factor can still reach the sign-in screen and
acquire a pending session; the acceptance check "a practice user without MFA cannot reach tenant
data" is task T14's, and is not proved by this task. Nothing reaches tenant data at all yet.

**The code screen is behind a wait ladder** from task T18: three free attempts per account and then
waits of 1, 2, 4, 8 and 15 minutes, on one counter shared with the passkey, the recovery code and both
re-authentication routes. Six digits with a one-step window either side is three valid codes in a
million, refreshing every thirty seconds, so the ladder is what makes that number mean something; the
ten-minute pending window and the correct password it costs to reach the screen bound how long and how
often, not how many. See "Login protection" below.

**The first factor is enrolled from the password-only pending session.** Whoever holds the password
first can enrol their own authenticator. Task T14 decided to accept that for Phase 2 (decision 0023
section 10): the window is ten minutes, a password change or an operator reset refuses every pending
session opened before it, an unconfirmed enrolment is discarded with the password that could see it,
and the enrol screen takes a lock on the identity row so a stale session cannot plant a secret. The
residual, stated rather than hidden: an unconfirmed secret **is** still shown again to any session
holding the current password, because the screen deliberately returns the same secret until
enrolment is confirmed. The practical control is unchanged — have the person enrol immediately after
the password is handed over.

**Recovery arrived with task T14.** Ten single-use recovery codes, and
`ots:reset-identity-factors` for an account that has lost everything — see "Recovery codes" below.
Re-enrolment is still refused once setup is finished, because changing a credential is not a Phase 2
operation.

## The second factor: passkeys

WebAuthn passkeys as a **second** factor, not passwordless sign-in (Phase 2
deliverable 5, decision 0021, task T13). The password is still the first factor, and an accepted
ceremony marks the same session mark a code does.

| Route | Declares | What it does |
| --- | --- | --- |
| `GET /sign-in/passkey/enrol` | `ots.central:pending` + `ots.passkeys` | the registration ceremony |
| `POST /sign-in/passkey/enrol` | `ots.central:pending` + `ots.passkeys` | finishes registration |
| `GET /sign-in/passkey` | `ots.central:pending` + `ots.passkeys` | the sign-in ceremony |
| `POST /sign-in/passkey` | `ots.central:pending` + `ots.passkeys` | checks one assertion |
| `GET /sign-in/second-factor` | `ots.central:pending` | where a passed factor lands |

`ots.passkeys` is **not** an access declaration. `RouteDeclarations` counts only the three access
aliases, so each route still declares exactly one rule and the pinned route table reads
`ots.central:pending` whether passkeys are on or off. The routes are registered either way: a route
table that differed per environment could not be pinned, and "the route does not exist here" would be
a different answer from "the route refuses here".

### Passkeys are off by default

`OTS_PASSKEYS` defaults to false, and the value must be a **strict boolean** or the application
refuses to boot — Laravel's `env()` casts only `true`, `false`, `(true)`, `(false)`, `empty` and
`null`, so `OTS_PASSKEYS=1` would arrive as the string `"1"` and be true by accident.

Turning it on has two further boot requirements, both refused by
`OpenTibbStack\Core\Identity\PasskeyScope` with one sentence naming the key and the variable:

- the **canonical central host** — the first entry of `OTS_CENTRAL_HOSTS` — must not be the tenant
  domain space. A relying-party ID is matched by domain suffix, so a credential registered for
  `ots.test` can be presented on every practice subdomain under it, and the central second factor
  would be reusable on a practice hostname;
- it must be a domain name, not an IP address. (That one is unreachable today: `CentralHosts`
  already refuses an IP literal as an entry. It is kept as a fail-closed second lock.)

It must also be served over **https on port 443**. The origin is built as `https://` plus the
canonical host with no port, and `CentralHosts` refuses an entry carrying one — so an installation
serving HTTPS on another port cannot use passkeys.

The **test suite pins both** `OTS_CENTRAL_HOSTS` and `OTS_PASSKEYS` in `phpunit.xml`, with
`force="true"`, so the values a developer sets in `.env` to try passkeys locally never reach the
tests — without the pin they did, because PHPUnit's `<env>` only sets a variable that is not already
set and Laravel loads `.env` immutably.

### A secure context is required, which is why local TLS is needed

WebAuthn runs only in a secure context: https, or `localhost`. `http://ots.test` is neither. When
`navigator.credentials` or `isSecureContext` is unavailable the page says so plainly and the button
is disabled, rather than failing silently. See "Trying passkeys on a development machine" below.

### The relying party and the origin come from configuration only

The relying-party ID is `CentralHosts::canonical()` and the origin is `https://` plus it, built once
in the service provider and handed to `OpenTibbStack\Core\Identity\PasskeyCeremonies` as closures.
Never from `$request->getHost()`, `getSchemeAndHttpHost()`, `X-Forwarded-Host` or any other header
(`AGENTS.md` rule 17): a Host header an attacker controls is the whole attack the origin check exists
to stop. The scheme is the literal `https`; there is no legitimate `http` origin for a passkey.

The current host **is** read, for one thing only: whether to *offer* a passkey. Off the canonical
host a ceremony cannot run, so a passkey-only account is shown a page naming the right address and
**is not redirected** — the session cookie is host-only, so a redirect between central hosts arrives
with no pending session and sends somebody who has just typed their password back to the form.

### OTS does not implement WebAuthn

`web-auth/webauthn-lib` does, and exactly one class — `PasskeyCeremonies` — may name it. The
opposite answer from decision 0020's for RFC 6238, and for the opposite reason: that algorithm is 25
lines against published test vectors, this one is several hundred lines of parsing attacker-supplied
binary for which no comparable set of published test vectors was found for this task.

`tests/Architecture/PasskeyLibraryBoundaryTest.php` fails the check command if a second class names
the library, if any attestation support but the none-only one appears, or if anything from the FIDO
metadata half of the library is named. It is deliberately strict enough that even a mention in prose
trips it.

### Ceremony parameters

`attestation: none`, `userVerification: preferred`, `residentKey: discouraged` and
`excludeCredentials` listing the account's existing credentials. Constants, not configuration: a
deployment that could change them could lock every enrolled authenticator out at once.

`none` because verifying a real attestation needs a metadata service, a trust store and a process for
updating it, and the library's own advisory history is concentrated in exactly that code. `preferred`
because the password is the first factor; requiring user verification would make the passkey a
two-factor credential on its own and lock out every security key without a PIN. `discouraged` because
the identity is known from the pending session, so every ceremony supplies `allowCredentials` and a
discoverable credential consumes a scarce slot on a hardware key for nothing.

The UV flag is **not** required and **not** recorded — there is no column for it.

### The challenge

32 bytes from `random_bytes()`, held in the session with its purpose (`create` or `get`) and the time
it was issued. **Five minutes**, measured by the server; the browser is told the same figure as its
`timeout` hint, but that hint is advisory.

Single use, and **consumed before verification** — a challenge left standing after a failed ceremony
is a challenge somebody can grind signatures against. A challenge issued for one ceremony is refused
at the other, as an unknown challenge, with no reason reported.

**One challenge per session.** Each page load replaces the previous one, so a second tab invalidates
the first. That is the deliberate trade: a per-tab store would mean a tab identifier from the client
deciding which challenge is valid.

### The signature counter

A received counter above the stored one is accepted only from strictly below, by a compare-and-swap
`UPDATE` whose affected-row count is checked — the database is the arbiter, so two concurrent POSTs
carrying one assertion cannot both pass.

A received counter of **zero** is accepted only while the stored one is still zero. That is what lets
always-zero platform authenticators work, Apple and Android passkeys among them, without opening a
replay window: a credential that has ever reported a non-zero count can never fall back to the zero
branch.

A stored counter above zero with a received one that is not higher — **zero included** — is a
regression. It is refused, and it is the one audited refusal in Phase 2. The credential is **not**
auto-disabled: disabling it would let one replayed assertion lock a real person out of their own key.

`identity_passkey` is not a protected table and there is no narrower MySQL grant until Phase 4, so a
hand-written `UPDATE` can move the counter backwards. `PasskeyCounterTest` asserts that as a gap.

### What a credential row holds

`credential_id` (`varbinary(1023)`, unique) and `public_key` are **plain**, and `label` is
**encrypted**. That reads backwards until the reason: a credential id is a random handle that travels
in the clear in every `allowCredentials` list, a public key is public by construction, and neither can
produce a signature — but a label is a sentence somebody typed about their own device, and people type
names. 1023 bytes is the specification's maximum for a credential id; the unique index covers the
whole value and needs no prefix.

Ten passkeys per identity, enforced in the service rather than the schema. The wait ladder task T18 put
in front of confirming an enrolment slows that path down without bounding it, so the cap is still the
thing that bounds it.

A label is 1 to 64 characters of valid UTF-8 with no control characters, measured with `mb_strlen` so
a non-Latin script gets the same allowance. A ceremony response is capped at 8 KB.

### Enrolling a factor now needs more than a password

**This changed task T12 as well.** Enrolling any factor — an authenticator app or a passkey — is
permitted only when the account holds **no confirmed factor of either kind**, or when **this** pending
session has already passed one (decision 0021 section 6).

Before task T13 each factor guarded only its own kind, so a password holder could add a passkey to an
account already protected by an authenticator app, or the other way round: a second factor added by
somebody who only ever proved the first. Both directions are now refused, in one class,
`OpenTibbStack\Core\Identity\SecondFactorEnrolment`, that both services ask.

An **unconfirmed** authenticator enrolment may always be finished, so an abandoned half-setup does not
lock an account out of its own.

### A pass belongs to the sign-in that earned it

Starting a new pending session clears the pass, its method and any challenge, and the pass records
which identity earned it — read back only for that identity, while the session is still inside its
window.

This closes a hole that was real in merged task T12 code: `Session::regenerate()` keeps the session
data, so a pass earned by one identity survived into the next sign-in in the same browser. It was
latent then, because nothing read the mark; it stops being latent the moment the enrolment rule above
reads it.

### What is audited, and what is not

`identity.passkey_enrolled` when a credential is stored, `identity.passkey_verified` when an
assertion is accepted, and `identity.passkey_counter_regressed` for the regression above. All three
name the identity by `subject_id` with `tenant_id` null, carry the context
`{"second_factor":"passkey"}`, and are written inside the same landlord transaction as the row change
— so a credential that cannot be audited was not registered, and the session is not marked.

**Showing a ceremony's options is not audited.** Nothing is usable until a response verifies, and an
entry per page view would append a row every time somebody reloaded.

**Every other refused ceremony writes nothing**, for the reason a refused code writes nothing. The
regression is the exception because reaching it needs a valid signature over a live single-use
challenge, which needs the credential's private key — so it is bounded by possession of the key
rather than by anybody's willingness to guess.

### Where a password lands

| Confirmed authenticator | Passkey | Passkeys usable here | Destination |
| --- | --- | --- | --- |
| no | no | no | authenticator enrolment |
| no | no | yes | authenticator enrolment, passkey offered |
| yes | no | either | the code screen |
| no | yes | yes | the passkey screen |
| no | yes | no | a page saying so — see below |
| yes | yes | yes | the passkey screen, code screen offered |
| yes | yes | no | the code screen |

"Usable here" means passkeys are on **and** this is the canonical central host. The decision is
`OpenTibbStack\Core\Contracts\ChoosesSecondFactor`, in core; the application maps its slugs to routes
and must refuse an unrecognised one rather than guess.

The two dead ends are told apart deliberately. **Wrong host** is something the person can act on, by
opening the canonical host, and the page names it. **Unavailable** is not: the installation has
switched passkeys off while somebody's only factor was a passkey, and nothing they can do from a
password-only session helps — enrolling an authenticator would need a passed factor, and their only
factor is the one that is off. From task T14 that is the answer only when the account holds **no
unused recovery code**: with one, the same account lands on the recovery screen instead, gets in with
a code, and is then offered an authenticator app. With none, it needs an operator running
`ots:reset-identity-factors`.

### Trying passkeys on a development machine

Passkeys cannot work on `http://ots.test`. To try them:

1. Enable SSL in Laragon so it issues a certificate for `*.ots.test`, and trust its root CA in
   Windows. (`mkcert -install` is the alternative if you already use it.)
2. Put a dedicated central host **first**, so it becomes canonical, and turn passkeys on. `auth` is
   already a reserved label, so no practice can hold it:
   `OTS_CENTRAL_HOSTS=auth.ots.test,ots.test` and `OTS_PASSKEYS=true`.
3. Browse to `https://auth.ots.test/sign-in`.

Step 2 moves every generated URL onto `auth.ots.test`, because the canonical host is also the host
the system generates URLs on. `ots.test` stays central and still serves the sign-in screen, so a
password typed there lands on the wrong-host page rather than on a broken ceremony.

### What happens when a ceremony does not finish

The browser half tells two failures apart by one question: was a POST attempted?

| What failed | Sentence | Button | Next click |
| --- | --- | --- | --- |
| The browser, before anything was sent — a certificate error, a cancelled prompt, a timeout | `PasskeyController::BROWSER_FAILURE` | enabled, unchanged | runs the ceremony again |
| A POST was attempted and not accepted — a refusal, a non-JSON answer, a network failure | `PasskeyController::REFUSAL` | enabled, relabelled `PasskeyController::RETRY` | reloads the page |

The split exists because the server consumes a challenge **before** it verifies anything. A browser
refusal never reached the server, so the challenge in the page is still usable and clicking again is
a real retry. A POST spends it, so the only way forward is a page that carries a new one — which is
why that path reloads rather than starting a second ceremony with spent options. Each click builds a
fresh decoded options object and never writes over the data block, so the strings in it stay strings.

Every sentence is a constant on `PasskeyController`, passed to both views and read from a data
attribute: `data-refusal`, `data-browser-failure`, `data-retry` and `data-unsupported`. The script
carries no text of its own, renders with `textContent`, and never shows an error name, an error
message, a status code or a response body. Only the unsupported state leaves the button disabled; no
failure does.

The suite cannot run JavaScript — there is no JavaScript test runner in this repository and task T13
does not add one — so what the Pest tests prove is that both pages carry the four attributes with the
exact texts.

### What is not built

**It is still not enforced.** A practice user with no factor at all reaches the sign-in screen and
acquires a pending session; the acceptance check "a practice user without MFA cannot reach tenant
data" is task T14's.

**Nobody is signed in by the ceremony itself.** An accepted ceremony marks
`ots.second_factor_at`, `ots.second_factor_method` and `ots.second_factor_identity`, and task T14
reads all three plus the pending identity before it calls the guard — see "Finishing the sign-in"
below.

**Behind the same per-account wait ladder as the code screen** from task T18, which is the point of
there being one counter: a passkey ceremony and an authenticator code are two ways of answering the
same question, and answering it wrongly costs the same either way.

**Recovery arrived with task T14.** A recovery code gets somebody in when a passkey cannot be used
here, and `ots:reset-identity-factors` removes every passkey when there is no code either. Storing a
passkey also discards an unconfirmed authenticator setup, in the same transaction — see "Recovery
codes" and "The credential version" below.

**No attestation verification**, by choice, so "only FIPS keys" or "no software authenticators" is not
a policy this can express.

**No Content-Security-Policy.** There is none in the skeleton today, and task T13 does not add one —
security headers are a cross-cutting change. What task T13 does is leave nothing in the way: the
browser code is a static file at `public/js/passkey.js` loaded with a relative path, the ceremony
options are a non-executable `<script type="application/json">` data block, and there is no inline
script, no `eval` and no third-party host. A later `script-src 'self'` needs no exception for any of
it.

## Finishing the sign-in

The last step of central sign-in (Phase 2 deliverable 5, decision 0022, task T14). A passed factor
does not sign anybody in; `POST /sign-in/continue` does.

**One class may call Laravel's guard.** `OpenTibbStack\Core\Identity\SignInSession` names the `Auth`
facade and nothing else in `packages/*/src` or `skeleton/app` may name the facade, the `auth()`
helper, the `auth` container binding, a guard contract as a type, or `login()`, `loginUsingId()`,
`onceUsingId()` or `setUser()` on any receiver.
`tests/Architecture/GuardCallBoundaryTest.php` scans for each of those — over the files' **code**,
with comments stripped, so the eight files that explain the boundary do not trip it — and fails the
check command on a second file. The same sweep pins the raw pending session keys to
`PendingSecondFactor`, so the pass is always read through the window and the identity binding that
class applies. It is a Pest test and not a PHPStan rule for decision 0021 section 2's reason: the
guard is reachable five ways and only one of them is a static call.

The guard is reached through the facade rather than injected on purpose. A constructor parameter
would have made `CoreServiceProvider` name the guard to fill it, and the provider is inside the
scanned tree.

**Why there is a Continue step at all.** Enrolling a further factor is permitted only from a pending
session that has already passed one (decision 0021 section 6), and the enrolment screens declare
`ots.central:pending`. Signing somebody in the instant a factor passed would have ended the pending
session and made "Add a passkey" unreachable for the one session allowed to use it. So the pass
stands, the second-factor page offers what is still possible, and Continue is what the person asks
for when they are done.

**What is re-read at the guard.** A pending session carries an identity id and two marks and can be
up to ten minutes old, so the row is read fresh and four things are checked again: the row still
exists, it still has a password, it still holds a confirmed factor of either kind, and its account
type may sign in. The account-type rule lives in one class, `Identity\MaySignIn`, asked by the
password step and by this one — decision 0020's rule for coders, kept literally. Every refusal
answers with the sign-in screen and **ends the attempt**, because a refusal leaves a pass in the
session and a pass is what permits enrolling a further factor.

**Audit.** `identity.signed_in` is committed **before** the guard is called, so a landlord database
that cannot be written signs nobody in and answers 503. Its actor is the account:
`actor_id` is the row id and `actor_label` is `identity:<id>` — never the email address, because an
audit row is never updated, never re-wrapped and never pruned, so an address there is permanent
personal data that `actor_id` already makes unnecessary (decision 0022 section 2). The released
identities migration's docblock says the actor label uses the address; that sentence is wrong from
this task on, and `AGENTS.md` rule 23 forbids editing a released migration, so decision 0022 is the
record. The password step and both factor steps keep the `system` actor: a correct password alone
does not prove the person at the keyboard.

**What the session keeps.** `SessionGuard::login()` calls `regenerate(true)`, which destroys the
stored record, mints a new session id and replaces the CSRF token while keeping the session **data** —
so the pending keys have to be forgotten by hand. The identity, the password time, the pass and any
challenge all go; when the factor was passed and which one it was are copied to `ots.factor_at` and
`ots.factor_method` first, for re-authentication in task T17 and the Phase 4 dashboard. Clearing the
pending keys is also what makes `ots.central:pending` refuse a signed-in person: the mode reads
"pending", not "pending or signed in".

**Sign-out ends the session before it touches the guard.** `SessionGuard::logout()` resolves the
account first, which is a `SELECT` on the landlord database run before anything is cleared, so an
unreachable landlord would throw out of the guard and leave a signed-in session standing. The id is
captured, the session is invalidated, and only then is the guard called — by which point its own
session key has gone and `user()` reaches no database. `identity.signed_out` carries the account as
its actor when there was one, and `system` when the session was only ever pending.

### What is not built

**No session security.** No idle timeout, no absolute timeout, no re-authentication for sensitive
actions and no sign-out everywhere: deliverable 13, task T17. Until it ships, a session that is
already signed in cannot be ended by anybody but the person holding it.

**Throttled from task T18.** Every passkey POST is charged against the same per-account counter the
code screen uses, before the signature is checked.

## Recovery codes

The way back in when the authenticator app or the passkey cannot answer (Phase 2 deliverable 5,
decision 0023, task T14). Ten codes per identity, each one single use, shown once.

**What a code is.** 15 bytes from `random_bytes()`, Base32 (RFC 4648) with no padding — 120 bits
divides by 5 exactly, so it is 24 characters with nothing to pad and no `=` to mistype. It is shown
in six groups of four; spaces and hyphens are stripped on the way back in and lower case is folded
up, so a person can type what they saved however they saved it. The first 8 characters are a plain
**selector** and the last 16 are hashed with the framework hasher. The split is what makes an attempt
cost **one** hash comparison and one `SELECT` rather than one per stored code; a selector cannot be
presented on its own, which is the call decision 0021 section 4 already made for a credential id.

**One POST creates a set, and nothing else does.** `POST /sign-in/recovery-codes`, declared
`ots.central:pending`, from a session that has already passed a second factor. Never a GET — a GET
that minted credentials could be triggered from an `<img>` tag, and a GET that reissued them on
reload would hand a fresh set to a back button — and never inside a factor enrolment or verification
response, so nobody is shown ten credentials in passing. The response carries `Cache-Control:
no-store` and **there is no route that shows them again**. Somebody who closes that page creates a
new set.

**Creating one costs real time.** Ten bcrypt hashes at the shipped `BCRYPT_ROUNDS=12` measured
**1.84 s** on the development machine (8.2 ms at the suite's `BCRYPT_ROUNDS=4`). They are all hashed
**before** the transaction opens, so none of that is spent holding a row lock.

**Signing in is not finished until a set exists.** `POST /sign-in/continue` refuses while the
identity holds no unused code, and that is the one refusal there that leaves the session standing:
the second-factor page offers "Create recovery codes" instead of Continue, and the count is named
once three or fewer are left. Every other refusal ends the session where it is decided, because a
refusal leaves a pass behind and a pass is what permits enrolling a further factor.

**Replacing a set that still has unused codes needs a pass by an authenticator app or a passkey**,
never by a recovery code — otherwise one stolen code is a path to ten fresh ones. With none left, any
pass will do, including the one earned with the last code.

**Using one.** `GET /sign-in/recovery` serves the form only when there is an unused code to type, and
the working screens link to it only when the account really holds one. The wrong-host page links to
it too, after the address it names: somebody there can fix the problem by opening the right host, and
should not spend a single-use code to avoid the trip. A code is accepted only for an account that
still holds a **confirmed** factor — a recovery code is a way back into an account that has a second
factor, never a substitute for enrolling one.

**Audited:** `identity.recovery_codes_created` with a count, and `identity.recovery_code_used`, both
inside the same landlord transaction as the write, both with the `system` actor because they are
written from a pending session. The spend entry deliberately does not say how many codes are left. A
refused code writes nothing, for the reason tasks T9, T12 and T13 each give.

## The credential version

`identities.credential_version` is a counter, raised by `ots:set-identity-password` and by
`ots:reset-identity-factors` (decision 0023 section 7).

**Why taking the password away was not enough.** A pending second-factor session is good for ten
minutes, and during those ten minutes somebody who learned the old password can still enrol a factor,
create recovery codes or ask to finish signing in. Nulling the password closes the next sign-in and
does nothing about the session already standing. The version makes the change retroactive across that
window.

`PendingSecondFactor::begin()` records the version off the row that was read **before** the password
was compared, and never from a fresh read: a change that commits while bcrypt is running therefore
leaves the session holding the old number, which is refused. The other way round would have handed
the holder of an old password a session that looked current.

One class, `Identity\CredentialVersion`, holds the comparison, and every step that shows or stores a
factor secret, creates or spends a recovery code, or completes a sign-in asks it — **under a lock on
the identity row** wherever that step writes, inside the transaction that does the writing. Showing
the authenticator secret counts as writing: that screen creates the factor row on its first call, so
without the lock a session stale by a reset could plant a secret it knows, which the real person
would then be shown.

A session that cannot say which version it saw is refused. That is also what happened to every
session that was pending when the migration added the column: one re-typed password inside one
ten-minute window.

**A session that is already signed in carries this number too** (task T17). It is stamped with the
version read under the lock inside the transaction that audits the sign-in, and the session gate
compares it on every later request against the identity row the guard loads anyway. That is what makes
both commands reach a session that is already signed in, on every host, with no session index and no
extra query — see "Session lifetime" below.

## Resetting an account's factors

```powershell
# The id, or no --id at all and the address is prompted for, hidden.
php artisan ots:reset-identity-factors --id=12

# A reason is required. The prompt is preferred, because an option value is
# written to your shell history and is visible in the process list.
php artisan ots:reset-identity-factors --id=12 --reason="Lost phone, ticket OTS-1."
```

The operator's way back for somebody locked out (decision 0023 section 9). It refuses
`--no-interaction`: the reset is confirmed by typing **the identity id back**, because the one mistake
worth catching is resetting the wrong account.

Before the prompt it prints what is about to go — "1 authenticator, 2 passkeys, 7 unused recovery
codes" — and never an address, a device label or a code. Then, in one transaction with the identity
row locked first: the authenticator row, every passkey and every recovery code are deleted, the
password is set to null and the credential version is raised. The password goes with the factors so
that there is no instant at which the account has a password and no second factor.

The account is then unreachable until an operator sets a new password with
`ots:set-identity-password` and hands it over; the person enrols a factor again and creates a new
code set at their next sign-in.

`identity.factors_reset` carries the operator's reason and the counts that were **really** deleted,
not the ones printed before the prompt. The actor is the `cli` actor, like every other command's
entries.

**It does not end a session that is already signed in.** Phase 2 has no session index and no sign-out
everywhere, so the reset takes the account back from the next sign-in onward. Task T17 owes the rest,
and `MASTERPLAN.md` carries it as an open item.

## The handoff to a practice

Decision 0004: "Sign-in: once on a central domain, then a token hands off to the tenant
subdomain", and the token "is single-use, short-lived and bound to one user and one tenant".
Decision 0024 is how that is built. Task T10's first pull request shipped the mechanism
behind `OpenTibbStack\Core\Contracts\HandsOffToTenant`; the second ships the screens, so all
of it is now reachable from a browser: the practice list on `/account`, the four legs, the
practice landing page and the way out again.

### Four legs, two hosts

| Leg | Host | What happens |
| --- | --- | --- |
| 1 | a central host | The person chooses a practice. The server reads the membership row they named, refuses unless it is theirs, admits the pairing, remembers the practice in the central session, and sends the browser to the practice. |
| 2 | the practice host | A fresh **browser handle** is minted into the practice host's own session, and the browser goes back to the central host it came from. |
| 3 | a central host | The token is minted, bound to that identity, that practice and that handle, and sent to the browser in a page that posts it onward. |
| 4 | the practice host | The token is verified, checked against the handle this host's session holds, spent with one conditional statement, audited, and only then is the guard called. |

### Why four and not two

Because of the browser handle, and the handle is the whole point. Without it, a link carrying
an attacker's token signs the victim into the attacker's practice, and the victim then types
patient records into a database the attacker reads. Single use and a short life do not touch
that attack — the attacker is spending their own token on purpose. Binding the token to
something the receiving host put in the browser **before** the token existed is what closes
it, and that needs a leg on the practice host first.

The handle is a secret while it is live: whoever learns one can bind a token of their own to
the browser that holds it. So it expires on the token's own clamp, it is replaced on every
arrival, and it is forgotten on every exchange, accepted or refused. What is left, and
decision 0024 states it: somebody who can read a central host's access log **live**, within
that window, holds a usable handle.

### The token never travels in a URL

A query string puts a credential in the practice host's access log, in the `Referer` of every
sub-resource on the page that answers it, and in browser history. A fragment never reaches the
server and still survives in history. So the token travels in a **POST body**, from an
auto-submitting form, with `Cache-Control: no-store`.

That is the one cross-host POST in the flow, and it carries the practice host's own session
cookie. `session.same_site` is `lax`, and a browser sends a Lax cookie on a cross-origin POST
only between **same-site** hosts — so **every central host must sit under the tenant domain
space** (`ots.test`, or anything below it) for the handoff to work from it.
`OpenTibbStack\Core\Tenancy\CentralHosts` still accepts a central host outside that space, for
a surface that never hands off; the **handoff** refuses on such a host at the first leg, with
the same one sentence every other refusal gives.

The check is a plain suffix test on a dot boundary and not a registrable-domain test, so it
also refuses some hosts a browser would call same-site — `auth.example.test` beside
`demo.example.test`. Deciding that correctly needs a public suffix list, which is a
dependency, a data file that goes stale and a new way for the application to refuse to start.
The test is conservative in the safe direction instead.

### One sentence for every refusal

A membership that does not exist, a membership belonging to somebody else, an account type
that may not sign in, an account with no password or no confirmed factor, a suspended
practice, an exited practice, a central host that cannot hand off, a handle that is not a
handle, a stale credential version, a token that was spent, a token that expired, a token for
another practice: one answer, naming no practice (decision 0015) and not saying which of them
it was.

At the exchange the **shape** of the refusal depends on the browser handle and never on the
token. A browser holding a live handle did leg 2 on this host a moment ago and is sent back to
the central host; a browser that does not gets the neutral not-found page, which is what a
stranger gets. Telling a dead token from an unknown one would say that the dead one was real.

### What the exchange does, in order

Inside one landlord transaction: the identity row is locked first (decision 0023 section 6),
then the admission — the account may sign in, holds a password and a confirmed factor, belongs
to this practice, the practice serves requests, and the credential version still matches what
the token recorded — then the spend, `UPDATE … WHERE id = ? AND used_at IS NULL AND expires_at
> ?` with the affected-row count checked, then the audit entry. After the commit: a session
already signed in **as somebody else** on this host is ended and audited, the factor time and
method the token carried are planted on this host's session for task T17, and the guard is
called, which rotates the session id.

A `read-only` practice is entered normally. Nothing in the exchange writes to a tenant
database — the token row, the identity, the membership and the audit entry are all landlord
rows and the session is in Redis — so the read-only write gate is never reached.

### What is audited

`identity.handoff_issued` on the central host and `identity.handoff_exchanged` on the practice
host, and they are the first identity entries in Phase 2 to carry a `tenant_id`. A sign-out on
a practice host now carries one too. A **refused** exchange writes nothing, like every other
refused sign-in surface in Phase 2, for the reason task T9's `MASTERPLAN.md` row gives. Task T18
wrote the bounded record it owed, and put a ceiling of twenty per account per ten minutes on the
**issue** leg, which is the one that mints a row and spends a hash. The exchange leg has no limit of
its own: it burns the browser handle on its first attempt whatever the answer, and a per-practice
ceiling there would let one stranger block a whole practice.

### How long a token lives

`OTS_HANDOFF_TOKEN_TTL`, in seconds. Unset means 60, clamped to 15..300. The same value
expires the browser handle.

### Old rows

There is no scheduled cleanup. Every issue deletes **that identity's** spent and expired rows,
inside the transaction that is already open. It loses no audited fact: both facts worth
keeping are audit entries, append-only and never pruned. It does cost one question — "was a
token issued and never used" can no longer be answered from the table once a later issue has
swept it, and is answered from the audit log instead.

### The six routes, and what each page says

| Route | Declares | What it is |
| --- | --- | --- |
| `POST /handoff` | `ots.central` | Leg 1. The body names a **membership id** and nothing else. A POST because it writes: the chosen practice is remembered in the central session. |
| `GET /handoff/issue` | `ots.central` | Leg 3. The one response in OTS that ever carries a handoff token, as a form that posts it to the practice. `Cache-Control: no-store`. |
| `GET /practice/enter` | `ots.practice:guest` | Leg 2. Mints the browser handle into the practice host's own session and sends the browser back. |
| `POST /practice/enter` | `ots.practice:guest` | Leg 4. The exchange, and the one CSRF-exempt path in OTS. |
| `GET /practice` | `ots.practice` | The landing page inside a practice: a membership, and deliberately not a permission. |
| `POST /practice/sign-out` | `ots.practice` | Leaving. An ordinary CSRF token, because the page that submits it is served by this host. |

All four legs answer with `Referrer-Policy: no-referrer`: two of them carry a handle in a
query string and one carries a token in a body.

**`/account` is the practice picker** (deliverable 4, task T11), and there is no second route
for it: a second URL would be a second place the membership list is rendered. One form per
membership, each posting that membership's id. Every membership is listed, and each entry
carries the **practice's name with its subdomain as smaller secondary text beside it**, both
inside the one button so that a screen reader reads both. A long name wraps rather than
widening the list.

The list carries **no practice state**: a suspended practice is listed like any other and
choosing it answers the one refusal sentence, because a page that marked it unavailable would
be per-practice state readable from a central host. **One membership still renders the list**
— entering it automatically would make the page a redirect, and "Leave this practice" comes
back here, so somebody who had just left the only practice they belong to would be sent
straight back in. An account that is a member of nothing gets one plain sentence.

**The order is name, then subdomain**, sorted in PHP and never in SQL: case is ignored on the
name, and the subdomain breaks a tie, so two practices sharing a name still come out in one
fixed order and every view of the page is the same bytes. Decision 0015 forbids an index and
an `ORDER BY` on `tenants.name` outright, and the column is ciphertext from Phase 3 on. The
practices are **loaded in one query** whatever the number of memberships.

Showing the name is Max's decision of 2026-12-27, to be recorded as **decision 0025**: every
signed-in person, patients included, sees the names of their own practices. It supersedes the
"named by subdomain and never by `tenants.name`" half of one bullet in decision 0024 section 8
and nothing else in that section. **Decision 0015 is unchanged** — `tenants.name` stays
classified `encrypted`, and a practice name still reaches no log line, no exception message,
no URL, no cache key, no queue payload and no audit entry; a test drives all four legs of the
handoff and checks every header, every log line and every audit column for it. 0015's reason
for the classification is that a solo practice is very often named after its practitioner, so
the schema cannot tell an organisation's name from a person's; the one reader of this list is
the account that holds the memberships.

**`/account` and both refusals answer with `Cache-Control: no-store`**, because the page
carries personal data. One method sets it, so the page and the refusals that re-render it
cannot drift apart.

**Every refusal of either central leg is the account page again, with
`That practice is not available.` and status 422** — the same bytes for every cause, which is
what a test asserts rather than what a comment claims. The sentence names no practice, no
subdomain, no state and no account; the list under it is the one the person was already
looking at, and nothing says which entry was refused or why.

**The issue page needs no JavaScript.** `public/js/handoff.js` submits the form, and the page
also carries an ordinary, always-visible **Continue** button rather than one inside
`<noscript>`: a script that is blocked, missing, stale in a cache or broken by an extension
leaves a `<noscript>` block silent, and the person still has to get into the practice.

**The practice landing page says nothing about the practice.** No name, no subdomain, no
address, no account type and no role — everything on it is true of everybody who can reach it.
Its sign-out form is the one form in the application with a relative action, so that the
subdomain is not spelt into the page.

### The one way a refused exchange differs from an unknown host

A `POST /practice/enter` from a browser holding **no live handle** answers
`NeutralNotFound::response()` — the same status and the same body bytes an unknown host gets.
The **headers** differ by one thing: this refusal happens inside the routed request, after
`StartSession`, so the response also carries the session and XSRF cookies, where a host the
platform has never heard of is refused before any session exists and carries none.

The cookies are deliberately not stripped. Stripping them would be a second code path whose
only job is keeping two answers in step, and what the difference tells a stranger is that a
session was started here — which `GET /` (declared `ots.public`) and `GET /practice/enter`
already say out loud on every practice host, each by answering at all.
`tests/Feature/Identity/HandoffNeutralBytesTest.php` asserts the status, the body and every
other header equal, and names the difference. The neutral page sends **no** `Referrer-Policy`,
on either host: a header one host sent and the other did not would be the oracle the page
exists to prevent.

### Leaving a practice

`HandsOffToTenant::leave()` is the contract method the second pull request adds. It ends
**this host's** session, audits it with the practice on the entry, and answers the central
origin to go back to — the host this browser came from, which the practice session has held
since leg 2, and the canonical central host when it holds none or holds one that cannot hand
off.

The central host is read **before** the session is ended, because ending it is what throws it
away. The exchange has to write the same value back for one case: an exchange that finds
somebody else signed in on this host ends that session first, and invalidating it takes the
stored host with it, so somebody who has just entered would be signed out onto the canonical
host rather than onto the one they hold a session on.

### Signing out of a practice ends one session; signing out centrally ends them all

Cookies are host-only and practice sessions sit in per-tenant Redis key spaces, so somebody who
has entered two practices and the central host holds three independent sessions.
"Leave this practice" ends one of them, and that is what it says.

The **central** `Sign out` ends every one of them (task T17). It raises the credential version,
which every signed-in session of that account is stamped with, so each of the others ends on its
next request wherever it is. See "Session lifetime" below.

### Trying the handoff by hand

The handoff cannot be exercised over plain http: every origin is built with the literal
`https` (`Tenancy\TenantHost`), for the reason decision 0021 section 3 gives for the passkey
origin. So this needs local TLS on `ots.test` and on `*.ots.test`, exactly as the passkey
screens do — see **Wildcard subdomains** below for the hostnames, and the passkey section for
the certificate.

Two practices, one account in both, from a clean landlord database. Each of these commands
needs an **interactive terminal**: the practice name, the email address and the password are
prompted for rather than passed as arguments, because an argument is written to the shell's
history file and is visible in the process list to every account on the machine.

```sh
cd skeleton

# Two practices. The argument is the subdomain; the name is prompted for and is
# never echoed back (decision 0015).
php artisan ots:create-tenant demo
php artisan ots:create-tenant clinic-two

# One account that may sign in. The type is the argument, the address is
# prompted for, and the confirmation line prints the identity id — call it 1
# below.
php artisan ots:create-identity practice-user

# Its password, prompted for twice, for the id that command printed.
php artisan ots:set-identity-password 1

# A membership of each practice. The tenant is named by id or subdomain, the
# identity by id; omit the identity to be asked for the address instead.
php artisan ots:add-identity-membership demo 1
php artisan ots:add-identity-membership clinic-two 1
```

Then, in a browser: sign in at `https://ots.test/sign-in`, enrol an authenticator app, save
the recovery codes, and choose Continue. `/account` lists both practices by the names the two
`ots:create-tenant` runs prompted for, with `clinic-two` and `demo` beside them, ordered by
name. Choosing one is four requests across two hosts and looks like one click; the practice
page offers **Leave this practice**, which puts you back on `/account` on the central host you
started from — which is why the picker never enters a single membership automatically.

To see the four legs rather than the click, open the browser's network panel with "preserve
log" on: `POST /handoff` → 303, `GET /practice/enter` → 303, `GET /handoff/issue` → 200, then
`POST /practice/enter` → 303. To see the refusal, suspend one practice. An active practice
goes through read-only first (decision 0008), so that is two commands, and a third puts it back
afterwards:

```sh
php artisan ots:set-tenant-state demo read-only --reason="trying the refusal"
php artisan ots:set-tenant-state demo suspended --reason="trying the refusal"
php artisan ots:set-tenant-state demo active --reason="finished trying the refusal"
```

Choose it while it is suspended: the account page comes back with one sentence, naming neither the practice nor the state,
and `demo` is still in the list, because the list carries no state. Entering `clinic-two`
still works, which is the thing worth seeing.

## Session lifetime

A signed-in session ends after a period without use, after a fixed total time however busy it has
been, and the moment the account's credentials change or the person signs out anywhere
(MASTERPLAN Phase 2 deliverable 13, decision 0026).

One middleware decides all of it: `OpenTibbStack\Core\Identity\EnforceSessionLifetime`, alias
`ots.session`, in the `web` group and pinned in the middleware priority list immediately after
`ShareErrorsFromSession` and immediately before the access declarations. It is not an access
declaration — a route carrying it still declares exactly one rule — and no route has to ask for
it: `tests/Architecture/SessionGateCoverageTest.php` fails if any registered route but `/up` does
not run it.

### Four causes, one sentence

| Cause | What happened |
| --- | --- |
| `idle` | No request that counted as activity for longer than the idle limit. |
| `absolute` | More than the absolute limit since the **central** sign-in, however busy. |
| `credential_version` | `ots:set-identity-password`, `ots:reset-identity-factors`, or the person signing out somewhere else. |
| `unstamped` | The session cannot say when it began or what it was opened against. |

All four answer the same way: the session is ended, one `identity.session_ended` entry is written
with the cause in its context, and the browser is sent to `/session-ended`, which says "Your
session has ended. Please sign in again." A request that expects JSON gets 401 with the same
sentence instead. A POST gets a 303, so the browser follows it with a GET.

**A session nobody comes back to writes nothing.** The causes are noticed on the next request; with
no next request Redis simply drops the key. The log answers "this session was ended by the
platform", never "every session that ever lapsed".

**A dead session does not block a page a stranger may use.** The gate always ends and audits it, but
a route whose declaration admits somebody with no identity — `ots.public`, `ots.central:guest`,
`ots.central:pending`, `ots.practice:guest` — then carries on as a stranger. Without that, a stored
practice session from yesterday would interrupt `GET /practice/enter` and the handoff would fail
every morning.

### The two settings

| Variable | Default | Limits |
| --- | --- | --- |
| `OTS_SESSION_IDLE_MINUTES` | 60 | 5 to 120 |
| `OTS_SESSION_ABSOLUTE_HOURS` | 12 | 1 to 24 |

A value outside the limits, a value that is not a whole number, and an absolute limit shorter than
the idle one are each **refused at boot**, naming the variable and the limits. They are not clamped:
these decide how long an unattended clinic screen stays able to reach medical records, and a platform
that quietly served two hours where an operator wrote ten would be a platform whose security setting
is whatever the code felt like. (`OTS_HANDOFF_TOKEN_TTL` clamps, because a token lifetime outside its
range costs a retry.)

**The clock is per host.** An hour of work inside one practice does not keep the central session
alive, and does not keep another practice's session alive either: each is reached by its own
requests, and a session nobody sends a request to is a session nobody is using.

**The absolute deadline is measured from the central sign-in** and travels to a practice on the
handoff token row (`identity_handoff_token.session_started_at`). Entering a practice never extends
it, and nothing in OTS moves it forward.

### `SESSION_LIFETIME` is the store, not the session

It is shipped as 1440 (one day), and it is **not** a third deadline. Measured in Laravel 13.46.0:
`session.lifetime` is the Redis TTL (`CacheBasedSessionHandler::write()` puts with `$minutes * 60`)
and the cookie expiry (`StartSession::addCookieToResponse()`), and both are re-armed on **every**
request because `Store::save()` writes with no dirty check. On its own it is a sliding window and
nothing more.

What ends a session is the gate. What this value has to do is outlive the idle limit, and OTS refuses
to boot when it does not: Redis would otherwise drop the session before the idle rule could end it,
the end would be silent and unaudited, and a practice host would answer the neutral not-found page
where it should be sending the person back with one sentence. One day is chosen so that somebody
returning the next morning is told their session ended.

### Cookie flags, refused at boot

- `SESSION_SECURE_COOKIE` must be true outside `local` and `testing`. The cookie carries a signed-in
  identity. The two relaxed environments are the ones with no TLS to mark it for — a secure cookie
  on plain http never comes back, so every sign-in would appear to work and no session would survive
  a redirect.
- `SESSION_SAME_SITE` must be `lax`, in every environment. `strict` drops the cookie on the handoff's
  cross-host POST and breaks entering a practice; `none` sends it on any cross-site POST, and that
  POST is the one path in OTS exempt from the CSRF check.
- `SESSION_ENCRYPT` stays false, deliberately. `APP_KEY` and Redis are both on the app server, so
  encrypting the payload protects nothing against a compromised database server — no session byte is
  there — and costs a cipher operation per request on every host. What keeps the session harmless is
  a rule instead: **nothing personal goes in the session**. It holds an identity id, three
  timestamps, a factor slug and a handoff tenant id.

### One sign-out control

The central `Sign out` ends every session the account holds, on every host and every device. There is
no separate "sign out everywhere" button: two controls, one of which leaves three practices open, is
a choice nobody wants to have to get right while handing a shared machine over. The button says so
underneath it.

- It raises the credential version, which also refuses a half-finished sign-in and an unspent handoff
  token belonging to that account. That is the same statement said once more: what is revoked is the
  account's ability to open a session with what it was opened with.
- **A pending session raises nothing.** Somebody who knows only the password must not be able to sign
  the owner out of everything.
- **The asking session always ends**, even when the others could not be. If the revocation fails the
  person is told, in one sentence, that other sessions may still be open.
- `POST /sign-out` is the one route the gate does not answer on, by route name: somebody whose session
  went idle and who presses "Sign out" must still end their practice sessions. CSRF still applies, and
  the version is raised only when the asking session's stamp still matches the row.

### What a test cannot prove here, and what to check by hand

The suite moves an injected clock and reads configuration; five things are only observable in a real
browser against a real Redis, and they are worth one pass before a release:

1. **The real 419.** `PreventRequestForgery` returns early under the test runner, so no test can see
   one. Check by hand that a POST with a dead session on a practice host gives the redirect and not a
   419.
2. **The cookie and the Redis TTL.** Sign in, leave the browser longer than the idle limit, come back,
   and see the sentence rather than a working page; `redis-cli TTL <prefix><session id>` shows a value
   that slides with each request.
3. **The absolute cap over a long day.** Set `OTS_SESSION_ABSOLUTE_HOURS=1` on a staging host, stay
   active, and be signed out on the hour.
4. **`SESSION_SECURE_COOKIE` in production.** Unset it once on a staging host and see the boot refuse.
5. **Cross-host behaviour.** The 303 from a practice host to the central host arrives with the central
   session cookie intact under `SameSite=Lax`.

### What is not built

- **A device list, and ending one named other session.** Both need a landlord row per session, which
  no deliverable asks for. Decision 0026 section 3 records what is given up.
- **A polling marker.** Nothing in Phase 2 polls. When something does, the rule is that the **route**
  says it polls and no header ever decides it: `Request::ajax()`, `prefetch()` and `isPrecognitive()`
  each read a header a client sets, and a session's life may not depend on a claim the client makes.

## Confirming it is you, before a sensitive action

The second half of deliverable 13 (decision 0026 section 13, task T17 PR B). A route declares
`ots.recent`, and a signed-in session whose last authenticator-app or passkey pass is older than
**300 seconds** is sent to `GET /re-authenticate` with a 303 before the handler is entered. A request
that expects JSON gets **403** with one sentence instead.

Three things about the alias:

- **It is not an access declaration.** A route carrying it still declares exactly one rule, so the
  pinned route table does not change.
- **It runs after the host rule and the permission check, and before the CSRF check.** Somebody who
  holds no identity, or holds it but not the permission, meets that declaration's own answer first: a
  prompt to confirm says "this route exists and you may use it", which a 403 does not.
- **A POST that it stopped is never replayed.** The person confirms, lands on `/account`, and presses
  the button again. Nothing travels in a URL and nothing of the stopped request is kept.

**Only an authenticator code or a passkey counts.** A recovery code does not: it is the way back in
when a factor is not to hand, it is single use, and spending one says the factor was unavailable. An
account whose only factor is a passkey, on an installation with passkeys switched off, cannot confirm
at all and needs `ots:reset-identity-factors`; off the canonical central host it is told where its
passkey works.

**A code is single use across both surfaces**, because `identity_totp.last_step` is one column: the
code that just signed somebody in is refused here, and the page says so before anybody types.

A confirmation writes `identity.reauthenticated` with the kind of factor and nothing else, inside the
same transaction as the write that spends the credential, under a lock on the identity row that
re-compares the session's credential stamp. If any of it fails, no pass is recorded. **A refused
confirmation writes nothing of its own**; task T18's bounded record covers it, and both routes are
charged against the same per-account counter the sign-in second factor uses.

### No production route is behind it yet

Task T16 (impersonation) is the first consumer. The middleware is proved by a test-only route in
`tests/Feature/Identity/ReAuthenticationGateTest.php`, and
`tests/Architecture/MiddlewareOrderTest.php` fails the check command the day a production route gains
the alias without that file being revisited. Nothing redirects anybody to `/re-authenticate` in this
release; the page is reached by its own address.

### Trying the page by hand

The pages and the real credentials are the half a test cannot prove. The gate's own redirect and its
403 are proved only by Pest in this release, because no production route carries the alias — T16 is
where those meet a browser. Five minutes, on the canonical central host:

1. Sign in with your authenticator app, then open `/re-authenticate`. The code form appears, with the
   "each code can be used once" sentence above it.
2. Type the code you just signed in with. It is refused with one sentence and a 422. Wait for your app
   to show the next code, type that, and you land on `/account`.
3. In the landlord database: exactly one new `identity.reauthenticated`, `subject_type` `identity`,
   `subject_id` your row id, `tenant_id` null, context `{"second_factor":"totp"}` — and **nothing** for
   the attempt that was refused.
4. Sign out, sign in with a passkey, open `/re-authenticate`, press **Confirm** and touch the key. You
   land on `/account` and the entry says `{"second_factor":"passkey"}`.
5. Open `/re-authenticate` in two tabs and press **Confirm** in the older one. It is refused and the
   button relabels to "Try again"; pressing it again reloads the page, which is issued a fresh
   challenge, and that one works.

One more worth doing once: with `/re-authenticate` open, run `ots:reset-identity-factors` against the
account and then submit a code. You get `/session-ended` and an `identity.session_ended` entry with
cause `credential_version` — and no `identity.reauthenticated`.

### What it does not protect against

Stated rather than implied, because a confirmation prompt looks like more than it is:

- **A compromised browser.** Script in the signed-in page can wait for the person to confirm and then
  act inside the 300 seconds. A recent factor proves somebody was at the keyboard recently; it does
  not prove this request is theirs.
- **No binding to the action.** There is no "approve this specific thing", so one confirmation covers
  everything gated for five minutes.
- **A phishable factor.** A code can be read out over the telephone and a passkey cannot. The gate
  accepts either, so it is as strong as the weaker of the two an account holds.
- **Guessing.** This is not a rate limit, and it never became one. What task T18 added is a limit
  *beside* it: both routes are charged against the one per-account counter, so a signed-in session gets
  three free confirmations and then the ladder. The gate still proves presence rather than counting.
- **An unattended screen inside the idle window.** A confirmation given at minute 1 covers minutes 1
  to 6 for anybody who walks up.

### What is not built

- **Re-authenticating inside a practice**, and the journey back through the handoff. `ots.recent` is
  reachable only on a central host, because `GET /re-authenticate` declares `ots.central` and a
  practice subdomain answers the neutral not-found page. A practice route that wanted a recent factor
  needs a page on that host, a pass vocabulary on that host's own session, and a decision about
  whether a central pass counts there. Phase 5.
- **Asking for a particular factor.** The gate asks for a recent one, so an authenticator code
  satisfies an action a passkey would. Per-action factor strength, and binding a pass to one named
  action, go together and are Phase 5.
- **A link from `/account`.** Nothing needs one while no route is gated, and a link to a page that
  confirms nothing is a page somebody reports as broken. Task T16 adds whatever entry point its screen
  needs.

## Login protection

How guessing is slowed down (Phase 2 deliverable 14, decision 0027, task T18). Max decided the shape on
2026-12-28: a wait that gets longer after repeated failures.

### Charge before work

Every attempt is **charged before the credential is compared**, in one atomic Redis script that refuses
while a wait is in force and otherwise counts the attempt, starts the wait it causes, and allows it.

A counter that is read and then incremented lets any number of parallel requests read a count below the
limit before any of them increments it, so the gap between the two is what parallelism exploits. There
is no gap. `tests/Feature/Identity/LoginLimitRaceTest.php` measures it: twenty attempts made before any
of them finishes allow exactly six at the password stage and exactly four at the second-factor stage.

A request refused during a wait reaches **no bcrypt comparison, no HMAC over a shared secret, no
signature check and no row lock**, and is not counted — so hammering the endpoint cannot push the ladder
higher while somebody waits, and cannot spend the server's CPU either.

### Two ladders, one shared counter, three ceilings

| What | Key | Free attempts | Charged by | Cleared by |
| --- | --- | --- | --- | --- |
| Password | the address's pseudonym, or a known browser's row id | `OTS_LOGIN_PASSWORD_FREE_ATTEMPTS`, default 5 | every `POST /sign-in`, right or wrong | a **completed** sign-in, and only the ladder it went through |
| Second factor | the identity id | `OTS_LOGIN_FACTOR_FREE_ATTEMPTS`, default 3 | `POST /sign-in/totp`, `/sign-in/passkey`, `/sign-in/recovery`, `/re-authenticate`, `/re-authenticate/passkey` | a passed factor or a spent recovery code on any of the five |
| Enrolment | the identity id | the same 3 | `POST /sign-in/totp/enrol`, `POST /sign-in/passkey/enrol` | a confirmed enrolment |

The waits are 60, 120, 240, 480 and 900 seconds, staying at 900, and they are constants rather than
settings. The ladder lives for a day, so going quiet for a quarter of an hour does not reset it.

Three ceilings cap work rather than guesses, and never audit: `GET /sign-in/totp/enrol` 30 per account
per 10 minutes, because it creates a row and locks the identity row to do it; `POST /sign-in/recovery-codes`
5, because a set is ten bcrypt hashes; `GET /handoff/issue` 20, because each press mints a row and spends
a hash.

**Three surfaces have no limit at all, deliberately.** `POST /sign-out` and `POST /practice/sign-out`,
because a limit must never stop somebody ending their own session — and because a stranger pressing
either writes nothing and performs no `UPDATE`. `POST /sign-in/continue` neither charges nor checks:
somebody who has just passed a factor must not be stopped by a counter an attacker filled.

### A correct password is charged too

There is no refund, and that is the point. Only a **completed** sign-in clears a password ladder.
Without it, somebody holding a password could write `identity.password_verified` rows without limit by
never pressing Continue. A correct password clears **nothing** on the second-factor counter either,
which closes the bypass that otherwise exists: an expired pending session is replaced by signing in
again with the same password, and the guesses would start over.

### An unknown address waits exactly as a known one does

Otherwise the difference is readable off one response, and the sign-in screen's one-sentence refusal
would have been for nothing. So every address is keyed the same way, by a **keyed derivation**
(`OTS_PSEUDONYM_KEY`, `OpenTibbStack\Core\Encryption\AddressPseudonym`, proposal 0007): an address in a
cache key is `AGENTS.md` rule 11, and an unkeyed digest of one is the same thing in practice because
addresses are guessable. Every value `EmailAddressInput` refuses shares one fixed handle.

`tests/Feature/Identity/LoginLimitEnumerationTest.php` asserts the same status, the same body bytes, the
same `Retry-After` and **zero hashes** for a known, an unknown and a malformed address once a wait is in
force.

### Somebody who knows only your address cannot keep you out of your own machine

A browser that has **completed** a sign-in for an account is charged against a ladder of its own
(`identity_known_browser`, cookie `ots_known_browser`). A stranger filling the shared ladder therefore
says nothing about what the owner's usual machine may do.

A practice computer is shared, so a handle is not a person: the table is unique on
`(handle, identity_id)` and the ladder is chosen by the pair, so two people at one keyboard each keep
their own. At most ten rows per account, ninety days from `last_seen_at` enforced on the server, and the
**row id** rather than the handle is what reaches Redis — the handle is a secret while its rows are
live. It buys a separate ladder and nothing else: never the password, never a factor, never the shared
counter. `ots:set-identity-password` and `ots:reset-identity-factors` delete an account's rows and clear
its ladders, after their own transaction commits — and **nothing in that step may throw**: the password
is already set, or the factors are already gone, and an exception there would print a failure for work
that succeeded. With no `OTS_PSEUDONYM_KEY` the shared ladder is the one thing skipped, with one log
line naming the setting and saying the command succeeded; it expires on its own within a day.

**What is left.** Somebody who keeps one refused attempt every fifteen minutes against an address keeps
a *brand-new* browser out of that account. The known-browser allowance is what makes that survivable
rather than fatal, and it only helps somebody who has signed in on that machine before.

### The answer, and the record

A wait answers **429** with one sentence — "Too many attempts. Try again in 2 minutes." — and
`Retry-After`. Not the surface's own 422, because nothing about the request was read; and a status of
its own is safe here only because all three kinds of address can reach it.

The sentence says how long, in **whole minutes rounded up**, with "1 minute" in the singular: somebody
told one minute and refused at fifty-nine seconds reads the platform as broken, and nobody reading a
screen can use seconds. It is the same sentence for every address, because the seconds it is built from
are the same. `Retry-After` keeps the **seconds**, which is what the header is defined as.

A client that asked for JSON gets the sentence and one flag, `"wait": true`. `public/js/passkey.js`
reads that flag and renders a sentence of **its page's own**, carried on a `data-wait` attribute like
every other sentence it can show — it may never render a response body, and a wait is not a refusal:
nothing about the ceremony was wrong, so "that passkey was not accepted" would send somebody to look
for a broken key. The script also leaves the button alone, because the account's ladder is charged
**before** the challenge is consumed, so a refused ceremony spends nothing and the options in the page
are still good.

The audit record is bounded by its shape: `identity.sign_in_throttled` when a wait **starts or grows**,
with `stage` and `wait` and nothing else, and **nothing at all** for an address that holds no account —
there is no subject to name, and a dictionary run across a million addresses would otherwise be five
million rows in a table that is never pruned. Ceilings write nothing. A failed audit write does not
change the answer: the wait is already in force, and refusing differently would hand a reader of the
response the difference between an account that exists and one that does not.

**No address, readable or digested, reaches a Redis key, a log line or an audit row.** The log lines
login protection writes are composed sentences naming a class or a setting — never `report()` with an
exception object, because Laravel's formatter writes its stack trace and a trace taken underneath
`VerifyCredentials::verify()` carries the typed address as an argument.

### Nothing a credential touches reaches a stack trace

PHP writes the arguments of every frame into an exception's trace, truncating a string at fifteen
characters, unless `zend.exception_ignore_args` is on — and that is on in the shipped production
`php.ini` and in nothing else: not in PHP itself, not on a developer machine, not in every container
image. With it off, one reported exception from below `VerifiesCredentials::verify()` would write the
typed address **and the first fifteen characters of the password** into the application log.

So every parameter that carries a password, a code, a token, a secret or an address carries
`#[SensitiveParameter]`, which replaces the argument with `Object(SensitiveParameterValue)` whatever
the setting says. It is on the **published contracts** as well as the implementations, so an
implementer sees the rule; that changes no signature.

Two checks keep it there. `tests/Architecture/SensitiveParameterTest.php` walks every class under
`packages/core/src` and `skeleton/app` by reflection — an attribute is a language construct, and a
regular expression would pass on one written in a comment — and fails the check command on a string
parameter named `email`, `address`, `password`, `code`, `token`, `verifier` or `secret` without it,
with two probes so the walk cannot pass by reaching nothing and a reviewed exception list that is
currently empty. `tests/Feature/Identity/SignInTraceTest.php` turns the setting off, makes the audit
write fail during a sign-in with a correct password, and reads the log.

### It fails closed

A Redis that cannot be reached, or a derivation key that is missing or malformed, answers **503** on
every sign-in surface and signs nobody in. Failing open would turn one restarted Redis into an unlimited
guessing surface against every account at once, and `config/cache.php` already states the house rule: a
cache that cannot be reached is a platform that is down.

The counters live on the Redis **connection** and never on a cache store, because `SwitchTenantCache`
moves the default store's prefix with the current tenant and a counter that has to be one counter
wherever it is asked cannot be per practice.
`tests/Feature/Identity/LoginLimitTenantKeyTest.php` measures that the key is the same with a practice
current and without one.

**The limits store must not evict.** OTS cannot assert a server's `maxmemory-policy`, so it is an
operator requirement: run the Redis the counters use with `noeviction`, or give them a database of their
own. A restarted or evicted Redis hands every attacker one free allowance back.

### What is not built

- **No lockout.** A wait is all there is. An account is never locked, nobody is notified, and there is
  no unlock command.
- **No per-IP layer.** `bootstrap/app.php` calls `trustHosts()` and never `trustProxies()`, so
  `request()->ip()` is `REMOTE_ADDR` and behind a reverse proxy every request on the platform shares one
  address. A per-IP limiter on that deployment would refuse everybody at once.
- **No password rules.** The floor is still `PasswordInput::MIN_CHARACTERS`, twelve characters, with no
  composition rules and no blocklist. The breached-password check is task T19 and needs a decision,
  because it is a network call from a credential path.
- **No bound on how many sessions a stranger can start.** Every cookieless GET still creates a Redis key
  that lives for a day (see "Session lifetime"). That is closed at the reverse proxy, not here.

## Access: every route declares one rule

Deny by default (Phase 2 deliverable 10, `AGENTS.md` rule 15). A route is reachable because
it says so. Every route declares **exactly one** of four things, as middleware:

| Declaration | Means | What it enforces |
| --- | --- | --- |
| `ots.public` | open to anyone | nothing — it is the declaration itself |
| `ots.central` | a central screen for a signed-in person | an identity, and no current practice |
| `ots.central:guest` | a central screen anybody may reach, such as sign-in | no current practice; an identity is optional |
| `ots.central:pending` | a central screen for a session waiting for its second factor | no current practice; a pending second factor, inside its window |
| `ots.practice` | a page inside a practice that needs no particular permission | a current practice, an identity, and a membership of that practice |
| `ots.practice:guest` | the handoff exchange, which runs before anybody is signed in | a current practice; an identity is optional |
| `ots.can:<permission>` | a page inside a practice | the permission, in the current practice |

`ots.practice` arrived with task T10 and is the fourth. It exists because the handoff
exchange runs **on a practice host with nobody signed in**, and none of the other three can
carry such a route: `ots.public` enforces no host rule at all, `ots.central` refuses on a
practice host by design, and `ots.can` needs the identity the exchange is about to create.
Its bare mode asks for a membership as well as an identity, because a signed-in identity is a
central fact and says nothing about this practice.

```php
Route::get('/', fn () => view('welcome'))->middleware('ots.public');
Route::get('/roles', [RoleController::class, 'index'])->middleware('ots.can:core.roles.view');
```

The declaration may sit on the route or on its controller (`HasMiddleware`); both are read the
same way. Exactly one: two declarations is a route nobody reviewed, and is refused.
`ots.can` takes one permission name, never a list.

### A route that declares nothing is refused

Not by middleware. Core listens to the router's own `RouteMatched` event, so the check happens
for every route the router matches, whatever group or package it came from, before the
middleware pipeline is built. A route cannot opt out of it, and
`->withoutMiddleware('ots.can')` counts as declaring nothing rather than as passing the check.

`/up`, the health endpoint, is the one exemption, by exact path. It is Laravel's own route and
nothing can declare an alias on it.

### What each refusal looks like

| Cause | Answer |
| --- | --- |
| the route declares nothing, two things, an unknown permission, or an unknown central or practice mode | neutral not-found page |
| no current practice on an `ots.practice` route | neutral not-found page |
| no identity, or no membership of this practice, on a bare `ots.practice` route | neutral not-found page |
| no identity on an `ots.central` route | **302** to `/sign-in` |
| no pending second factor, or a stale one, on an `ots.central:pending` route | **302** to `/sign-in` |
| no identity on an `ots.central` route asking for JSON | neutral not-found page |
| no identity on an `ots.can` route | neutral not-found page |
| no current practice on an `ots.can` route | neutral not-found page |
| a current practice on an `ots.central` route | neutral not-found page |
| signed in, in this practice, and short the permission | **403**, `errors/denied` |

Two are answered honestly, and the rest get the page that says nothing, for the reason the neutral
page exists at all: a different answer per cause is an oracle.

The 403 is honest because the requester is already known to belong here. The redirect is honest
because it only ever happens on a central host, where the sign-in screen is reachable anyway, so it
tells a stranger nothing they could not learn by asking for `/sign-in`. The practice check inside
`ots.central` therefore runs **first**: on a practice subdomain the answer is the neutral page
whether or not anybody is signed in, because a redirect there would confirm that the subdomain
resolves to a practice. `ots.can` keeps the neutral page for the same reason — it only ever matches
on a practice subdomain, and reaching a practice from a central session is the handoff token
(task T10), not a redirect.

### The refusing declarations run before the CSRF check

`ots.central`, `ots.practice` and `ots.can` are ordered ahead of `PreventRequestForgery` in `bootstrap/app.php`.
Laravel does not put its CSRF middleware in the priority list and `SortedMiddleware` only reorders
entries that are in it, so until task T9 the CSRF check answered first: a POST with no token on a
practice subdomain was a **419** where the same POST on an unknown host is the neutral **404**, and
that difference tells a stranger the subdomain belongs to the platform.

The CSRF check still runs — it moved, it did not go. `tests/Architecture/MiddlewareOrderTest.php`
pins both facts, because no feature test can see a 419:
`PreventRequestForgery::handle()` returns early under the test runner.

**One path is exempt from the check altogether**: `practice/enter`, the handoff exchange
(task T10). It has to be — the form is served by the *central* host, which cannot read the
practice host's CSRF token and must never be able to, because the two sessions are host-only.
What replaces it is the browser handle, a random value in the practice host's own session
bound to a token that is single use and dead in a minute, which is what a CSRF token is plus
three properties a CSRF token does not have. The exemption also means **no 419 is reachable on
that path at all**, so the answer there is byte-identical to the answer on a host the platform
has never heard of. `tests/Architecture/CsrfExemptionTest.php` pins the list to exactly that
one path; a second entry needs a new decision.

### Where the answer comes from

`core.roles.view` is held by a role, a role is held by a person, and both of those are rows in
the practice's own database. Resolving one asks the landlord database first — does this
identity hold a membership of this practice at all — and only then reads the practice's
assignments and grants. No membership, no permissions, and the practice's database is not read.

A grant naming a permission the installed code no longer offers is dropped on the read, so it
denies. Several roles are additive. The answer is held for the request and is not cached
further: nothing writes a role, a grant or a membership yet, so there is nothing that could
clear a cache.

`Gate::allows('core.roles.view')`, Blade's `@can` and a controller's `authorize()` all reach
the same resolver as `ots.can`.

### CI

`tests/Architecture/RouteTableDeclarationTest.php` fails the check command when a registered
route declares nothing, declares two things, or names a permission the registry does not
offer — and when a declaration is found in a middleware group or in the global stack, which
would declare for every route at once. It also pins the whole route table, so a new route is a
visible diff.

`tests/Architecture/RoutesConfigCoreInternalTest.php` fails the check command when a file under
`routes/`, `config/` or `bootstrap/` names a core internal class outside a short reviewed list.

### What is not wired yet

Central sign-in finishes from task T14: a pending session that has passed a factor becomes a
signed-in one when the person chooses Continue, and `GET /account` is the first route to declare the
bare `ots.central`. Task T10 now takes it somewhere: `/account` lists the practices an account
belongs to and the four legs put somebody inside one — see **The handoff to a practice** above, where
task T11 made that list the practice picker, by name and subdomain. `ots.can` is still proved on
probe routes registered inside the tests, because no route in the
application declares a permission yet. There are no admin screens (Phase 5), no Livewire hook (Phase 5), no
procedural pages (Phase 5), no MFA or suspension check on the access path, and no field-level deny
(Phase 4). Serving files over HTTP from the local disk is off
(`filesystems.disks.local.serve`): those are framework routes that cannot declare anything, and
file storage is Phase 7.

**`ots.public` still runs after the CSRF check**, and deliberately: it enforces nothing, so its
position cannot leak anything today. But a future `ots.public` **POST** route that is reachable on
a practice host would reintroduce the 419-versus-404 difference the section above describes —
a POST with no token would be refused by CSRF with a 419 on a host where everything else answers
the neutral 404. The task that adds such a route owns moving `PublicRoute` ahead of
`PreventRequestForgery` as well. No code exists for it today.

## Wildcard subdomains

Every tenant lives on its own subdomain, and the tenant is resolved from that subdomain
early in the request, never from user input (decision 0003). So local development needs
`ots.test` for the central app plus `*.ots.test` for tenants — for example
`demo.ots.test` and `clinic-two.ots.test`.

Tenant resolution is live since task T5, so these hostnames now decide what answers at
all: `ots.test` serves the central side, a subdomain with a tenant row serves that tenant,
and anything else gets the neutral not-found page (see One host rule above). The rest of
this section sets up the hostnames themselves, and `OTS_CENTRAL_DOMAIN` in `.env` has to
name the same domain the web server serves.

### Windows: hosts file or a local DNS resolver

**The Windows hosts file does not support wildcards.** A line for `*.ots.test` does
nothing. Pick one of two approaches.

**Option A — one hosts line per subdomain.** Simple, no extra software, but you add a line
for every tenant you create. Edit `C:\Windows\System32\drivers\etc\hosts` as an
administrator:

```
127.0.0.1    ots.test
127.0.0.1    demo.ots.test
127.0.0.1    clinic-two.ots.test
```

**Option B — a local DNS resolver for a real wildcard.** Install a resolver such as
[Acrylic DNS Proxy](https://mayakron.altervista.org/) and give it one wildcard entry,
which then covers every tenant subdomain without further edits:

```
127.0.0.1    ots.test
127.0.0.1    *.ots.test
```

Acrylic keeps its entries in `AcrylicHosts.txt`; add the lines, restart the Acrylic
service, then point the Windows network adapter's DNS server at `127.0.0.1`. Option B is
worth the setup once you work with more than one or two tenants.

Verify either option with `scripts\check-env.ps1`, which resolves both `ots.test` and
`demo.ots.test` by DNS rather than by `ping`, so a firewall that drops ICMP cannot make a
working setup look broken.

### Windows: pointing Laragon at `skeleton/public`

The repository root is `C:\laragon\www\OpenTibbStack`, so Laragon's automatic site is
`opentibbstack.test` with its document root at the **repository root**. That root has no
`index.php`, so it will not serve the app. The web root must be
`C:\laragon\www\OpenTibbStack\skeleton\public`, and the hostname must be `ots.test` with a
wildcard alias.

Laragon regenerates its automatic site files, so edit the site file for this project
rather than the global config, and reload after every change
(**Menu → Apache → Reload** or **Menu → nginx → Reload**).

**Apache** — `C:\laragon\etc\apache2\sites-enabled\auto.OpenTibbStack.test.conf`:

```apache
<VirtualHost *:80>
    ServerName ots.test
    ServerAlias *.ots.test
    DocumentRoot "C:/laragon/www/OpenTibbStack/skeleton/public"
    <Directory "C:/laragon/www/OpenTibbStack/skeleton/public">
        AllowOverride All
        Require all granted
        Options Indexes FollowSymLinks
    </Directory>
</VirtualHost>
```

**nginx** — `C:\laragon\etc\nginx\sites-enabled\auto.OpenTibbStack.test.conf`:

```nginx
server {
    listen 80;
    server_name ots.test *.ots.test;
    root "C:/laragon/www/OpenTibbStack/skeleton/public";
    index index.php index.html;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass php_upstream;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

`php_upstream` is Laragon's own PHP-FPM upstream; keep whatever name Laragon generated in
the file you are editing instead of assuming this one.

Forward slashes work in both files on Windows and avoid escaping problems.

Once reloaded, `http://ots.test` serves the app and `http://demo.ots.test` reaches the
same app with a different host header — which is exactly what the Phase 1 tenant resolver
will read.

### Without a web server

`php artisan serve` binds one hostname and is fine for a quick check, but it cannot serve
wildcard subdomains, so it is not enough for tenant work from Phase 1 onward.

### Ubuntu

Use nginx plus a local resolver. The nginx server block mirrors the one above:

```nginx
server {
    listen 80;
    server_name ots.test *.ots.test;
    root /var/www/OpenTibbStack/skeleton/public;
    ...
}
```

For the wildcard, add one line to `/etc/dnsmasq.d/ots.conf` — `dnsmasq` does support
wildcards, unlike the hosts file:

```
address=/ots.test/127.0.0.1
```

Then restart `dnsmasq`. On a desktop Ubuntu running `systemd-resolved`, point
`systemd-resolved` at `dnsmasq` or disable the stub listener first, otherwise the two
compete for port 53.

In production, tenant subdomains are covered by a wildcard TLS certificate (decision
0002). Local development runs on plain HTTP.

## Daily commands

Run all of these from `skeleton/`.

| Command | What it does |
| --- | --- |
| `composer dev` | the development runtime: server, queue worker, logs and Vite |
| `composer check` | **the full check command** — style and strict types, PHPStan, Deptrac, Pest (which includes the MPL header check) |
| `composer test` | the test suite only |
| `php artisan ots:migrate-landlord` | run the landlord migrations (see Migrations above) |
| `php artisan ots:migrate-tenants` | run the tenant migrations in every tenant's own database (see Tenant migrations above) |
| `php artisan ots:create-tenant <subdomain>` | create a tenant: database, MySQL user, schema and row (see Creating a tenant above) |
| `php artisan ots:tenant-orphans` | report what a failed or interrupted tenant creation left behind. Repairs nothing (see Orphan detection above) |
| `php artisan ots:tenant-status` | report each tenant's state, whether its schema is current, and what is orphaned. Repairs nothing (see Tenant status above) |
| `php artisan ots:set-tenant-state <tenant> <state>` | move one tenant to another lifecycle state, with a reason, audited centrally (see Changing a tenant's state above) |
| `php artisan ots:create-identity <type>` | create a central identity with no password and no membership, audited centrally (see Creating an identity above) |
| `php artisan ots:add-identity-membership <tenant> [identity]` | give one identity access to one practice, audited centrally (see Adding a membership above) |
| `php artisan …` | any Artisan command |

`composer check` is the gate. Run it before reporting any task as done, and paste its real
output in your report (`AGENTS.md` rules 29 and 8). Never weaken a check to make a task
pass.

## Windows and Ubuntu in one repo

Development runs on Windows, production on Ubuntu, from the same code:

- Forward slashes in paths, in PHP and in config files.
- LF line endings. `.gitattributes` enforces this; `*.ps1`, `*.bat` and `*.cmd` keep CRLF.
  If `git config --global core.autocrlf` is `true`, set it to `input` or `false`.
- No Windows-only commands in project scripts. `scripts/*.ps1` are developer helpers and
  are never called by `composer check`.

## Troubleshooting

**`composer check` fails on a missing MPL header**, reported by
`tests/Architecture/MplHeaderTest.php`, which names the files. Every PHP file under
`packages/` and `tools/` needs the MPL 2.0 header. Let Pint add it, and run this *after*
plain `pint`, never before (see `../CONTRIBUTING.md` for why):

```sh
php vendor/laravel/pint/builds/pint --config ../pint-header.json ../packages tools
```

**`composer check` fails on a missing `declare(strict_types=1);`.** Pint adds it:

```sh
php vendor/laravel/pint/builds/pint
```

**Several `php.exe` on PATH.** `check-env.ps1` warns about this. The first one wins, and
it must be 8.4 — including for Composer, which reports its PHP in `composer -V`.

**MySQL turns out to be MariaDB.** Not supported (decision 0001). `check-env.ps1` fails
it. Install MySQL 8.4 LTS.

**The test suite refuses to run** with `Refusing to run tests: database [...] does not end
in _testing.` The guard in `tests/TestCase.php` allows only a MySQL database whose name
ends in `_testing` — the last line of defence against a test run wiping a development
database. Check `DB_DATABASE` in `phpunit.xml` (`ots_testing`), that the database exists,
and that the `ots` user can reach it.

**`demo.ots.test` does not resolve.** Expected with Option A until you add that exact
line; the hosts file has no wildcard. Option B handles every subdomain at once.

**`http://ots.test` shows a directory listing or a 403/404.** The document root is still
the repository root. Point it at `skeleton/public` and reload Laragon.

**`php artisan migrate` says it is disabled in OTS.** It is, along with the other Laravel
migrate commands. Run `php artisan ots:migrate-landlord`; the error message names the
replacement for whichever command you typed. See Migrations above.

**A new migration is not picked up.** It is probably in `database/migrations/` rather than
in `landlord/` or `tenant/`. Move it, or create the next one with `ots:make-migration`.

**The app refuses to boot with `The [tenant] connection must not configure [...]`** or
`multitenancy.tenant_database_connection_name must be [tenant]`. That is the tenancy
provider failing closed. Either a connection name was dropped from
`config/multitenancy.php`, or a database name, username or password was put on the
`tenant` connection. Those three are per-tenant and come from the tenant row; see Tenancy
above.

**Changed `.env` but nothing happened.** `php artisan config:clear`.

## Where things live

```
packages/core/      the framework core
packages/ui/        the OTS component set and theme layer
packages/modules/   first-party modules
skeleton/           this app
skeleton/tools/     OTS static-analysis rules (PHPStan)
docs/decisions/     agreed decisions — read-only for AI coders
scripts/            developer helpers (Windows PowerShell)
```

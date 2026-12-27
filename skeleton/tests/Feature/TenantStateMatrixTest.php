<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantJobRefusalReason;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Queue\TenantJobGate;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantQueue;
use OpenTibbStack\Core\Tenancy\TenantWorkStates;
use Tests\Support\CleansLandlordRows;
use Tests\Support\Console\ProbeForEachTenantCommand;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\Jobs\TenantWritingProbeJob;
use Tests\Support\QueuesTenantJobs;
use Tests\Support\RequiresRedis;
use Tests\Support\TestTenantAccounts;
use Tests\Support\TestTenantDatabases;

/*
 * The four tenant states against every path a request or a piece of work can
 * take (decision 0008, MASTERPLAN Phase 1 deliverable 7, task T10).
 *
 * Deliverable 7's acceptance checks are "In `read-only`, a write attempt through
 * the UI, a procedural page and a model call all fail" and "In `suspended`,
 * login, API and scheduled jobs are all refused". This file is both, as a matrix
 * rather than as a handful of cases, so a path that is served in the wrong state
 * is a failing row rather than a test nobody wrote.
 *
 * ## What stands in for what, and why
 *
 * Phase 1 ships **no login surface and no API** — MASTERPLAN carries the login
 * screen and the handoff exchange to Phase 2 and API v1 to Phase 6, both marked
 * "carried forward from Phase 1, which had no login surface / no API surface" —
 * and it ships no write route either, because every route has to declare the
 * permission it needs (`AGENTS.md` rule 15) and permissions arrive in Phase 2.
 *
 * So the routes here are registered by the test: a read, a write, the same two
 * under `api/`, and one standing in for a login screen. What that proves is the
 * thing T10 can prove — the global host gate answers before any handler is
 * entered, before routing, before the session starts — and not that the real
 * login screen and the real API refuse, which stays owed by those phases.
 *
 * ## Two tenants, provisioned for real
 *
 * One tenant carries all four states, its `state` column moved between cases.
 * That is a landlord write, which no state refuses, and moving it is also what
 * proves the gate reads the state per unit of work rather than caching it for
 * the process. The second tenant exists for one case only: that a per-tenant
 * command refused for one tenant still gives the others their turn.
 *
 * The probe table holds one opaque string. No personal or clinical data, ever,
 * not even made up (`AGENTS.md` rule 11).
 */

uses(
    CleansLandlordRows::class,
    CreatesTenantsForReal::class,
    RequiresRedis::class,
    QueuesTenantJobs::class,
);

/**
 * The probe table inside each tenant database.
 */
const T10_MATRIX_TABLE = 'ots_t10_matrix';

const T10_MATRIX_COLUMN = 'marker';

/**
 * The practice name both tenants are created with. Distinctive on purpose: a
 * page that leaked it would be caught by the notice-page test (decision 0015).
 */
const T10_MATRIX_PRACTICE = 'Quarryfield Osteopathy Rooms';

beforeEach(function (): void {
    $this->requireRedis();
    $this->prepareRealTenantCreation();

    ProbeForEachTenantCommand::forget();
    Artisan::registerCommand(new ProbeForEachTenantCommand);

    DB::connection(LandlordMigrations::CONNECTION)->table('failed_jobs')->delete();

    // The probe routes. The two tenant-only ones carry the tenant middleware;
    // the api ones are under `api/`, which is what makes the exception renderer
    // answer them as JSON (see bootstrap/app.php).
    //
    // Each also declares ots.public since Phase 2 task T7: every route declares
    // exactly one access rule, and what these probe is the tenant state, which
    // answers before a permission would be asked for.
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/t10/read', static fn (): string => 'rows:'.t10MatrixRows());
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/t10/write', static function (): string {
        t10MatrixWrite('ots-t10-web');

        return 'written';
    });
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/api/t10/read', static fn (): array => ['rows' => t10MatrixRows()]);
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/api/t10/write', static function (): array {
        t10MatrixWrite('ots-t10-api');

        return ['written' => true];
    });

    // The login stand-in. It records that the handler was entered at all, which
    // is the assertion for "no logins": a refused state must answer before this
    // can run.
    Route::middleware(PublicRoute::ALIAS)->get('/t10/login', static function (): string {
        $GLOBALS['ots_t10_login_reached'] = true;

        return 'login-handler';
    });

    $GLOBALS['ots_t10_login_reached'] = false;

    // One tenant, created active, with the probe table in its database.
    $this->tenant = app(CreateTenant::class)->create(T10_MATRIX_PRACTICE, 'quarryfield');

    $this->tenant->makeCurrent();

    Schema::connection(TenantConnection::NAME)->create(T10_MATRIX_TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string(T10_MATRIX_COLUMN, 191);
    });

    Tenant::forgetCurrent();
});

afterEach(function (): void {
    $this->drainQueues([$this->tenant]);

    Tenant::forgetCurrent();

    $this->cleanUpRealTenants();
});

/**
 * How many rows the probe table holds, read on the tenant connection.
 */
function t10MatrixRows(): int
{
    return DB::connection(TenantConnection::NAME)->table(T10_MATRIX_TABLE)->count();
}

/**
 * Write one marker row into the current tenant's probe table.
 */
function t10MatrixWrite(string $marker): void
{
    DB::connection(TenantConnection::NAME)
        ->table(T10_MATRIX_TABLE)
        ->insert([T10_MATRIX_COLUMN => $marker]);
}

/**
 * Move the tenant to a state, on the landlord row.
 */
function t10MatrixMoveTo(Tenant $tenant, TenantState $state): void
{
    Tenant::forgetCurrent();

    $tenant->forceFill(['state' => $state])->save();
}

/**
 * The rows the tenant's probe table holds, counted outside a request.
 */
function t10MatrixRowsFor(Tenant $tenant): int
{
    $tenant->makeCurrent();

    try {
        return t10MatrixRows();
    } finally {
        Tenant::forgetCurrent();
    }
}

/**
 * Every refusal reason this test wrote to the central audit log, for queued
 * jobs.
 *
 * Scoped to the entries after the test's own baseline. The audit log is
 * append-only, so an earlier test's refusal entries are still in the table
 * (task P2-T0d), and the exact lists asserted below are about this test's job.
 *
 * @return list<string>
 */
function t10MatrixJobRefusals(int $baseline): array
{
    $reasons = [];

    $entries = AuditEntry::query()
        ->where('id', '>', $baseline)
        ->where('action', TenantJobGate::AUDIT_ACTION)
        ->get();

    foreach ($entries as $entry) {
        $context = $entry->context;

        if (is_array($context) && is_string($context['reason'] ?? null)) {
            $reasons[] = $context['reason'];
        }
    }

    return $reasons;
}

function t10MatrixFailedJobs(): int
{
    return DB::connection(LandlordMigrations::CONNECTION)->table('failed_jobs')->count();
}

// --- The request paths ------------------------------------------------------

it('answers a web read per state', function (TenantState $state, int $status): void {
    t10MatrixMoveTo($this->tenant, $state);

    $this->get('http://quarryfield.ots.test/t10/read')->assertStatus($status);
})->with([
    'active' => [TenantState::Active, 200],
    'read-only' => [TenantState::ReadOnly, 200],
    'suspended' => [TenantState::Suspended, 503],
    'exited' => [TenantState::Exited, 404],
]);

it('answers a web write per state, and writes a row only where the state permits one', function (
    TenantState $state,
    int $status,
    int $rows,
): void {
    t10MatrixMoveTo($this->tenant, $state);

    $this->get('http://quarryfield.ots.test/t10/write')->assertStatus($status);

    expect(t10MatrixRowsFor($this->tenant))->toBe($rows);
})->with([
    'active' => [TenantState::Active, 200, 1],
    'read-only' => [TenantState::ReadOnly, 403, 0],
    'suspended' => [TenantState::Suspended, 503, 0],
    'exited' => [TenantState::Exited, 404, 0],
]);

it('answers an API read per state, as JSON', function (TenantState $state, int $status): void {
    t10MatrixMoveTo($this->tenant, $state);

    $response = $this->getJson('http://quarryfield.ots.test/api/t10/read');

    $response->assertStatus($status);

    expect($response->headers->get('content-type'))->toContain('application/json');
})->with([
    'active' => [TenantState::Active, 200],
    'read-only' => [TenantState::ReadOnly, 200],
    'suspended' => [TenantState::Suspended, 503],
    'exited' => [TenantState::Exited, 404],
]);

it('answers an API write per state, as JSON, and writes a row only where the state permits one', function (
    TenantState $state,
    int $status,
    int $rows,
): void {
    t10MatrixMoveTo($this->tenant, $state);

    $response = $this->getJson('http://quarryfield.ots.test/api/t10/write');

    $response->assertStatus($status);

    expect($response->headers->get('content-type'))->toContain('application/json')
        ->and(t10MatrixRowsFor($this->tenant))->toBe($rows);
})->with([
    'active' => [TenantState::Active, 200, 1],
    'read-only' => [TenantState::ReadOnly, 403, 0],
    'suspended' => [TenantState::Suspended, 503, 0],
    'exited' => [TenantState::Exited, 404, 0],
]);

it('lets a login attempt reach its handler only in a state that serves requests', function (
    TenantState $state,
    int $status,
    bool $reached,
): void {
    t10MatrixMoveTo($this->tenant, $state);

    $this->get('http://quarryfield.ots.test/t10/login')->assertStatus($status);

    // The assertion that matters for a suspended practice: the handler was never
    // entered, so there is nothing for a login screen to do — no credential
    // check, no session, no cookie. Phase 2 adds the real screen; the gate in
    // front of it is this one.
    expect($GLOBALS['ots_t10_login_reached'])->toBe($reached);
})->with([
    'active' => [TenantState::Active, 200, true],
    'read-only' => [TenantState::ReadOnly, 200, true],
    'suspended' => [TenantState::Suspended, 503, false],
    'exited' => [TenantState::Exited, 404, false],
]);

it('answers the serves-requests predicate the same way the host gate does', function (
    TenantState $state,
    bool $served,
): void {
    // Task T10 added `TenantWorkStates::permitsRequests()`, because the handoff
    // has to ask "does this practice serve requests" on a **central** host,
    // where no practice is current and `ResolveTenant` has nothing to say about
    // one. `ResolveTenant::refusalForState()` stays as it is, because it answers
    // more than a predicate can: it also decides which refusal a non-serving
    // state gets, the 503 notice page or the neutral not-found page.
    //
    // Two answers to one question, so they are pinned equal here over real
    // requests, in the shape `TenantSelectionTest` already pins
    // `permitsBackgroundWork()` against the queue gate. A state that the
    // predicate called serving and the gate refused would be a handoff token
    // issued for a practice nobody can reach.
    t10MatrixMoveTo($this->tenant, $state);

    $reaches = $this->get('http://quarryfield.ots.test/t10/read')->getStatusCode() === 200;

    expect(TenantWorkStates::permitsRequests($state))->toBe($served)
        ->and($reaches)->toBe($served);
})->with([
    'active' => [TenantState::Active, true],
    'read-only' => [TenantState::ReadOnly, true],
    'suspended' => [TenantState::Suspended, false],
    'exited' => [TenantState::Exited, false],
]);

it('never names the practice on the notice page or the not-found page', function (TenantState $state): void {
    // Decision 0015: a practice name is encrypted data, so it is never in a page,
    // a URL, a log line or an exception message.
    t10MatrixMoveTo($this->tenant, $state);

    $response = $this->get('http://quarryfield.ots.test/t10/read');

    $body = $response->getContent() === false ? '' : $response->getContent();

    expect($body)->not->toContain(T10_MATRIX_PRACTICE)
        ->and($body)->not->toContain('quarryfield')
        ->and($body)->not->toContain($this->tenant->database)
        ->and($body)->not->toContain((string) $this->tenant->id);
})->with([
    'suspended' => TenantState::Suspended,
    'exited' => TenantState::Exited,
]);

// --- A raw statement --------------------------------------------------------

it('refuses a raw write statement in every state but active', function (TenantState $state, bool $permitted): void {
    t10MatrixMoveTo($this->tenant, $state);

    $this->tenant->makeCurrent();

    $write = fn (): bool => DB::connection(TenantConnection::NAME)->statement(
        'insert into `'.T10_MATRIX_TABLE.'` (`'.T10_MATRIX_COLUMN.'`) values (?)',
        ['ots-t10-raw'],
    );

    if ($permitted) {
        expect($write())->toBeTrue()
            ->and(t10MatrixRows())->toBe(1);
    } else {
        expect($write)->toThrow(TenantWriteRefused::class)
            ->and(t10MatrixRows())->toBe(0);
    }

    // The read is served whatever the state: the connection is open and the
    // rows are readable, which is what read-only means (decision 0008).
    expect(DB::connection(TenantConnection::NAME)->select('select 1 as n'))->toHaveCount(1);
})->with([
    'active' => [TenantState::Active, true],
    'read-only' => [TenantState::ReadOnly, false],
    'suspended' => [TenantState::Suspended, false],
    'exited' => [TenantState::Exited, false],
]);

// --- Queued work ------------------------------------------------------------

it('runs a queued job for active and read-only, and refuses the write inside a read-only one', function (): void {
    $queue = TenantQueue::forTenant($this->tenant);

    // Active: the job runs and its write lands.
    $this->tenant->makeCurrent();
    dispatch(new TenantWritingProbeJob(T10_MATRIX_TABLE, T10_MATRIX_COLUMN, 'ots-t10-job-active'));
    Tenant::forgetCurrent();

    $this->workOneJob($queue);

    expect(t10MatrixRowsFor($this->tenant))->toBe(1)
        ->and(t10MatrixFailedJobs())->toBe(0);

    // Read-only: the job is admitted — T9 keeps read-only servable for
    // background work — and the write it attempts is refused from inside it.
    $this->tenant->makeCurrent();
    dispatch(new TenantWritingProbeJob(T10_MATRIX_TABLE, T10_MATRIX_COLUMN, 'ots-t10-job-readonly'));

    t10MatrixMoveTo($this->tenant, TenantState::ReadOnly);

    $this->workOneJob($queue);

    expect(t10MatrixRowsFor($this->tenant))->toBe(1)
        // The job failed rather than vanishing, and it failed on the write
        // rather than at the gate: no job refusal was recorded.
        ->and(t10MatrixFailedJobs())->toBe(1)
        ->and(t10MatrixJobRefusals($this->landlordAuditBaseline))->toBe([]);
});

it('never starts a job for a suspended or an exited tenant', function (TenantState $state): void {
    $queue = TenantQueue::forTenant($this->tenant);

    $this->tenant->makeCurrent();
    dispatch(new TenantWritingProbeJob(T10_MATRIX_TABLE, T10_MATRIX_COLUMN, 'ots-t10-job-refused'));

    t10MatrixMoveTo($this->tenant, $state);

    $this->workOneJob($queue);

    expect(t10MatrixRowsFor($this->tenant))->toBe(0)
        ->and(t10MatrixFailedJobs())->toBe(1)
        ->and(t10MatrixJobRefusals($this->landlordAuditBaseline))
        ->toBe([TenantJobRefusalReason::StateNotServable->value]);
})->with([
    'suspended' => TenantState::Suspended,
    'exited' => TenantState::Exited,
]);

// --- Console and scheduled work ---------------------------------------------

it('selects a tenant for a scheduled per-tenant run only while its state permits background work', function (
    TenantState $state,
    bool $selected,
): void {
    // A scheduled run is this command with no options: `routes/console.php`
    // documents scheduling the command, never the work.
    t10MatrixMoveTo($this->tenant, $state);

    $exit = Artisan::call('ots:test-each-tenant');

    expect($exit)->toBe(0)
        ->and(in_array($this->tenant->id, ProbeForEachTenantCommand::$ran, true))->toBe($selected);
})->with([
    'active' => [TenantState::Active, true],
    'read-only' => [TenantState::ReadOnly, true],
    'suspended' => [TenantState::Suspended, false],
    'exited' => [TenantState::Exited, false],
]);

it('refuses a write from inside a per-tenant command for a read-only tenant, and reports that tenant', function (): void {
    // The second tenant exists for this case alone: one tenant's refusal must
    // not take the others' turn away.
    //
    // Its id is the first one times ten, so its database name is the first
    // one's with a zero appended — the shape `CreatesIsolatedTenants` uses, for
    // the reason it gives. The name is remembered before the tenant exists,
    // because a creation that fails after CREATE DATABASE still leaves a
    // database behind and teardown drops only the names this process allocated.
    $this->nextTenantId *= 10;

    TestTenantDatabases::remember($this->expectedDatabase());

    // The account too (task T12), for the same reason: the row-derived drop
    // cannot see an account whose row is gone.
    TestTenantAccounts::remember($this->expectedAccount());

    DB::connection(LandlordMigrations::CONNECTION)
        ->statement('ALTER TABLE tenants AUTO_INCREMENT = '.$this->nextTenantId);

    $second = app(CreateTenant::class)->create(T10_MATRIX_PRACTICE, 'quarryfield-two');

    $second->makeCurrent();

    Schema::connection(TenantConnection::NAME)->create(T10_MATRIX_TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string(T10_MATRIX_COLUMN, 191);
    });

    t10MatrixMoveTo($this->tenant, TenantState::ReadOnly);

    $exit = Artisan::call('ots:test-each-tenant', [
        '--write' => T10_MATRIX_TABLE.':'.T10_MATRIX_COLUMN.':ots-t10-command',
    ]);

    $output = Artisan::output();

    expect($exit)->toBe(1)
        // Both tenants had their turn, in id order.
        ->and(ProbeForEachTenantCommand::$ran)->toBe([$this->tenant->id, $second->id])
        // The read-only one wrote nothing; the active one did.
        ->and(t10MatrixRowsFor($this->tenant))->toBe(0)
        ->and(t10MatrixRowsFor($second))->toBe(1)
        // The report names the failure by exception class and by subdomain, and
        // never by practice name (decision 0015).
        ->and($output)->toContain('TenantWriteRefused')
        ->and($output)->toContain('quarryfield')
        ->and($output)->not->toContain(T10_MATRIX_PRACTICE);
});

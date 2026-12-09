<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled work that runs once per tenant
|--------------------------------------------------------------------------
|
| Nothing is scheduled. Phase 1 has no per-tenant scheduled work, and inventing
| some would be building ahead (AGENTS.md rule 1). This note is here because the
| next person to add a scheduled command needs to know two things, and neither is
| guessable.
|
| 1. A command that works on tenant data uses
|    OpenTibbStack\Core\Console\RunsForEachTenant. It declares the three options
|    in its signature and puts its work in a closure:
|
|        protected $signature = 'ots:example
|            {--tenant=* : One tenant, by id or subdomain. Repeatable}
|            {--state=* : Run on these states instead of the default}
|            {--stop-on-failure : Stop at the first tenant that fails}';
|
|        public function handle(): int
|        {
|            return $this->runForEachTenant(function (Tenant $tenant): void {
|                // Runs with $tenant current. Every Cache::, Session:: and
|                // tenant connection call in here is that tenant's.
|            });
|        }
|
|    Selection, iteration, forgetting the tenant between tenants and after the
|    run, continuing past one tenant's failure, the report and the exit code are
|    all handled. By default it runs for the states that permit background work —
|    active and read-only — so a suspended practice, including one that is being
|    created right now, is left alone.
|
| 2. Schedule the command, never the work:
|
|        use Illuminate\Support\Facades\Schedule;
|
|        Schedule::command('ots:example')->dailyAt('02:00')->withoutOverlapping();
|
|    A closure scheduled directly runs with no tenant current, so anything in it
|    that touches tenant data reaches the fail-closed tenant connection and
|    throws. `withoutOverlapping()` matters because a per-tenant run takes as
|    long as the slowest practice.
|
| A scheduled command must not dispatch a tenant-aware job from outside a
| tenant's turn: dispatching one with no tenant current is refused
| (TenantJobRefused). Inside runForEachTenant's closure the tenant is current, so
| a dispatch there is correct and the job carries that tenant.
|
*/

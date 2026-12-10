<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Cache\Lock;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Enums\TenantStateChangeRefusal;
use OpenTibbStack\Core\Exceptions\TenantStateChangeRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\ChangeTenantState;
use OpenTibbStack\Core\Tenancy\TenantSelection;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * The platform-admin command that changes one tenant's state (Phase 1
 * deliverable 8, task T11).
 *
 * Decision 0008's rule for coders: "State changes need a reason and are audited
 * centrally." The reason is required here and the auditing is
 * {@see ChangeTenantState}'s, which is also where the ordering guarantee lives:
 * a tenant that is coming back to a state that serves requests has its schema
 * brought up to date **before** its state is written, and therefore before a
 * request, a queued job or a scheduled turn can be admitted for it.
 *
 * ## One command, not one per transition
 *
 * `ots:suspend-tenant`, `ots:resume-tenant` and friends would read better in a
 * runbook and would be four places for the transition rules and the
 * migrate-before-resume step to drift apart. One command keeps both in one
 * place, and {@see OpenTibbStack\Core\Tenancy\TenantStateTransitions} is the only thing that says which
 * moves exist.
 *
 * ## Which moves exist
 *
 * Decision 0008 names three: `active` to `read-only`, `read-only` to
 * `suspended`, `read-only` to `exited`. The three moves back are a task T11
 * build choice, recorded in `TenantStateTransitions` and `skeleton/README.md`.
 * Every move out of `exited` is refused.
 *
 * The set **fixes the order the states are passed through** — `suspended` and
 * `exited` are reached from `read-only` and from nowhere else. It does not limit
 * how quickly an operator passes through that order: two runs of this command
 * take a practice from `active` to `suspended` in seconds, and nothing here
 * prevents that.
 *
 * ## The reason is collected before the lock is taken
 *
 * The prompt happens first and the migration lock is taken afterwards. A lock
 * held while a terminal waits for a person to finish typing is a lock that
 * blocks every other app server for as long as that person takes, and the
 * operator cannot see that they are doing it.
 *
 * So the tenant row this command loads — to tell an operator at once that they
 * named a tenant that does not exist, before asking them for a reason — is only
 * ever used to say **which** tenant. By the time the lock is held it may be
 * minutes old, and another operator may have moved that practice meanwhile.
 * {@see ChangeTenantState::change()} therefore reads the state again under the
 * lock and decides everything from that row: nothing this command read before
 * the prompt decides anything.
 *
 * ## What is printed
 *
 * `id`, `subdomain`, the old state, the new state and how many migrations ran.
 * Never the practice name (decision 0015), never the database name, the MySQL
 * account or anything from the password (`AGENTS.md` rules 11 and 12), never the
 * driver's own message, and **never the reason** — it is stored encrypted
 * because it can hold anything a human types, including clinical detail, so it
 * does not go back to a terminal or into a message. Failures go to the
 * application log through `report()`.
 *
 * ## No tenant is left current
 *
 * The migration step makes the tenant current and gives it up in its own
 * `finally`; this forgets again around the whole run, the same belt-and-braces
 * `ots:migrate-tenants` uses.
 */
final class SetTenantStateCommand extends Command
{
    use ConfirmableTrait;
    use HoldsMigrationLock;

    /**
     * The longest reason that is stored.
     *
     * The column is an encrypted `text`, and encryption inflates what it is
     * given, so the limit is on the plaintext and is far below what the column
     * holds. A reason is a sentence from an operator, not a document.
     */
    public const int MAX_REASON_LENGTH = 1000;

    protected $signature = 'ots:set-tenant-state
        {tenant : The tenant, by id or subdomain}
        {state : The state to move it to: active, read-only, suspended or exited}
        {--reason= : Why. Required. Prompted for when this is an interactive terminal}
        {--force : Run without the production confirmation prompt}';

    protected $description = 'Move one tenant to another lifecycle state, with a reason, audited centrally';

    public function handle(ChangeTenantState $change, IsTenant $prototype, MigrationLock $locks): int
    {
        if (! $prototype instanceof Tenant) {
            // TenancyServiceProvider::boot() already refuses a configured model
            // that is not this one or a subclass of it, so reaching this means
            // a tenant model was bound past the configuration.
            $this->components->error(sprintf(
                'The configured tenant model [%s] is not the OTS landlord tenant model, so this command cannot '
                .'read or write a tenant\'s state (decision 0003).',
                $prototype::class,
            ));

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $state = $this->targetState();

        if ($state === null) {
            return self::FAILURE;
        }

        $tenant = $this->namedTenant($prototype);

        if ($tenant === null) {
            return self::FAILURE;
        }

        // Before the lock, deliberately. See the class docblock.
        $reason = $this->reason();

        if ($reason === null) {
            return self::FAILURE;
        }

        $lock = $this->takeMigrationLock($locks, MigrationLock::KEY_TENANTS);

        if ($lock === null) {
            // The refusal has been printed. Nothing was changed.
            return self::FAILURE;
        }

        try {
            return $this->apply($change, $tenant, $state, $reason, $lock, $locks);
        } finally {
            // A process that ran this command does not carry on with a tenant
            // attached to it. TenantMigrations forgets in its own finally; this
            // is what holds if a future change to it does not.
            Tenant::forgetCurrent();

            $this->releaseMigrationLock($lock, $locks, MigrationLock::KEY_TENANTS);
        }
    }

    /**
     * Make the change, and report it.
     */
    private function apply(
        ChangeTenantState $change,
        Tenant $tenant,
        TenantState $state,
        string $reason,
        Lock $lock,
        MigrationLock $locks,
    ): int {
        try {
            $result = $change->change($tenant, $state, $reason, $lock, $this->output);
        } catch (TenantStateChangeRefused $refusal) {
            $this->components->error($refusal->getMessage());

            if ($refusal->reason === TenantStateChangeRefusal::LockLost) {
                // The TTL advice, in the words the platform already uses for it.
                $this->components->error($this->lockLostMessage($locks, MigrationLock::KEY_TENANTS, 0));
            }

            return self::FAILURE;
        }

        if ($result->refusal === TenantStateChangeRefusal::SameState) {
            $this->components->info(sprintf(
                'Tenant [%d] at [%s] is already in state [%s], so nothing was changed and nothing was audited.',
                $result->id,
                $result->subdomain,
                $result->to->value,
            ));

            return self::SUCCESS;
        }

        $this->table(
            ['Tenant', 'Subdomain', 'Was', 'Now', 'Migrations'],
            [[
                (string) $result->id,
                $result->subdomain,
                $result->from->value,
                $result->to->value,
                (string) $result->migrations,
            ]],
        );

        return self::SUCCESS;
    }

    /**
     * The state asked for, or null when it is not one of the four.
     */
    private function targetState(): ?TenantState
    {
        $value = $this->argument('state');

        $state = TenantState::tryFrom($value);

        if ($state instanceof TenantState) {
            return $state;
        }

        $this->components->error(sprintf(
            'There is no tenant state [%s]. The states are: %s (decision 0008). Nothing was changed.',
            $value,
            implode(', ', array_map(
                static fn (TenantState $known): string => $known->value,
                TenantState::cases(),
            )),
        ));

        return null;
    }

    /**
     * The one tenant named on the command line, or null when it was refused.
     *
     * Resolved through {@see TenantSelection}, which is the platform's one
     * answer to "which tenant did the operator mean": `id` or `subdomain` and
     * nothing else, whatever the tenant's state, with the same refusal wording
     * `ots:migrate-tenants` prints. `name` is never matched and never printed
     * (decision 0015).
     *
     * The row that comes back says which tenant and nothing more. Its state is
     * read before the reason prompt and before the lock, so it is not a fact
     * this run may act on; `ChangeTenantState` reads the state again under the
     * lock.
     */
    private function namedTenant(Tenant $prototype): ?Tenant
    {
        $value = $this->argument('tenant');

        $selection = app(TenantSelection::class)->select($prototype, [$value], [], 'Nothing was changed.');

        if ($selection['refusal'] !== null) {
            $this->components->error($selection['refusal']);

            return null;
        }

        $id = $selection['ids'][0] ?? null;

        if ($id === null) {
            // Unreachable: a named selection either matches one tenant or
            // refuses. Fail closed rather than carry on with no tenant.
            $this->components->error('No tenant was selected, so nothing was changed.');

            return null;
        }

        $tenant = $prototype->newQuery()->find($id);

        if (! $tenant instanceof Tenant) {
            $this->components->error(sprintf(
                'Tenant [%d] is no longer there, so nothing was changed.',
                $id,
            ));

            return null;
        }

        return $tenant;
    }

    /**
     * The reason, from the option or from a prompt, or null when there is none.
     *
     * `--reason` is what automation passes. The prompt is preferred for a
     * person, because an option value is written to the shell history and is
     * visible in the process list while the command runs, and a reason can hold
     * anything a human types. A non-interactive run with no option is refused
     * rather than audited with an empty reason: decision 0008 requires one.
     */
    private function reason(): ?string
    {
        $option = $this->option('reason');
        $reason = trim(is_string($option) ? $option : '');

        if ($reason === '' && $this->input->isInteractive()) {
            $answer = $this->ask('Reason for this state change');

            $reason = trim(is_string($answer) ? $answer : '');
        }

        if ($reason === '') {
            $this->components->error(
                'A reason is required and none was given, so nothing was changed. Decision 0008: state changes '
                .'need a reason and are audited centrally. Pass --reason, or run this in a terminal and answer '
                .'the prompt — the prompt is preferred, because an option value is written to the shell history '
                .'and is visible in the process list.',
            );

            return null;
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            $this->components->error(sprintf(
                'That reason is %d characters and the limit is %d, so nothing was changed. A reason is a sentence, '
                .'not a document; the detail belongs in the ticket it names.',
                mb_strlen($reason),
                self::MAX_REASON_LENGTH,
            ));

            return null;
        }

        return $reason;
    }
}

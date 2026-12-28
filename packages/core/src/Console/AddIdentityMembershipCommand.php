<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use OpenTibbStack\Core\Identity\AddIdentityMembership;
use OpenTibbStack\Core\Identity\EmailAddressInput;
use OpenTibbStack\Core\Identity\EmailAddressRefusal;
use OpenTibbStack\Core\Identity\MembershipRefused;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantSelection;
use SensitiveParameter;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * Gives one identity access to one practice (Phase 2 deliverable 1, task T2b).
 *
 * The operator's way in to {@see AddIdentityMembership}, which is where the
 * write, the lock, the transaction and the audit entries live. This file is
 * about the conversation: what is asked for, what is shown back, and what is
 * never shown back.
 *
 * ## Two ways to name the identity, and only one of them is an argument
 *
 * The `identity` argument is an **id**. Omitting it makes the command ask for an
 * email address instead, because `identities.email` is classified `encrypted +
 * searchable` (decision 0017) and a command-line value is written to the shell's
 * history file and is visible in the process list to every account on the
 * machine. So an address is never an argument here, exactly as in
 * {@see CreateIdentityCommand}, and the address is never echoed back
 * afterwards: a confirmation names the identity by `id`.
 *
 * That has one consequence, and it is narrower than `ots:create-identity`'s:
 * **only the prompt path needs an interactive terminal**. A run that passes the
 * identity id needs no prompt and works under `--no-interaction`, which is what
 * automation and a runbook use.
 *
 * The argument order is `tenant` then `identity`, which is the opposite of how
 * the task reads, for a mechanical reason: Symfony refuses a required argument
 * declared after an optional one, so an optional `identity` cannot come first.
 *
 * ## The tenant is resolved through TenantSelection
 *
 * `id` or `subdomain` and nothing else, whatever its state, with the same
 * refusal wording `ots:migrate-tenants` and `ots:set-tenant-state` print. The
 * practice name is never matched and never printed (decision 0015).
 *
 * The row that comes back says **which** tenant and nothing more. Its state is
 * read before the address prompt, so it is not a fact this run may act on;
 * {@see AddIdentityMembership::add()} reads the row again under a row lock
 * inside the transaction and decides from that read.
 *
 * ## What is printed
 *
 * The membership id, the identity id, the tenant id and its subdomain.
 * **Never the address**, in a success line or in a refusal: a terminal is
 * scrollback and CI output, which is the kind of place AGENTS.md rule 11 names.
 * A duplicate is reported by the existing membership's `id`. The one
 * measurement that may be shown about a refused address is its length, because
 * that is the thing the operator has to change.
 *
 * An `identity` argument that is not an id is **not** quoted back either, for
 * the reason {@see identityId()} gives: the commonest way to get that argument
 * wrong is to type an address into it.
 *
 * ## What this command does not do
 *
 * No removal, no account-type change, no password and no sign-in. It grants no
 * role either: what an identity may do inside a practice is held in that
 * practice's own database (decision 0018), and a membership only says that
 * access exists.
 */
final class AddIdentityMembershipCommand extends Command
{
    protected $signature = 'ots:add-identity-membership
        {tenant : The tenant, by id or subdomain}
        {identity? : The identity, by id. Omit it to be asked for the email address instead}';

    protected $description = 'Give one identity access to one practice, audited centrally';

    public function handle(AddIdentityMembership $add, IsTenant $prototype, TenantSelection $tenants): int
    {
        if (! $prototype instanceof Tenant) {
            // TenancyServiceProvider::boot() already refuses a configured model
            // that is not this one or a subclass of it, so reaching this means
            // a tenant model was bound past the configuration.
            $this->components->error(sprintf(
                'The configured tenant model [%s] is not the OTS landlord tenant model, so this command cannot '
                .'read a tenant\'s state (decision 0003). Nothing was added.',
                $prototype::class,
            ));

            return self::FAILURE;
        }

        // Before anything is asked for, deliberately: there is no point asking a
        // person to type an address for a practice that does not exist.
        $tenant = $this->namedTenant($prototype, $tenants);

        if ($tenant === null) {
            return self::FAILURE;
        }

        $membership = $this->membership($add, $tenant);

        if ($membership === null) {
            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Membership [%d] added: identity [%d] may now enter tenant [%d] at [%s]. What they may do there is a '
            .'role in that practice\'s own database (decision 0018), and nothing here grants one.',
            $membership->id,
            $membership->identity_id,
            $tenant->id,
            $tenant->subdomain,
        ));

        return self::SUCCESS;
    }

    /**
     * Add the membership, or print why it was refused and return null.
     *
     * The two paths differ only in how the identity is named. Both reach the
     * same writer, which owns the transaction, the lock and the audit entries.
     */
    private function membership(AddIdentityMembership $add, Tenant $tenant): ?IdentityTenant
    {
        $argument = $this->argument('identity');

        try {
            if ($argument === null) {
                $address = $this->address();

                return $address === null ? null : $add->addByAddress($address, $tenant);
            }

            $identityId = $this->identityId($argument);

            return $identityId === null ? null : $add->add($identityId, $tenant);
        } catch (MembershipRefused $refusal) {
            $this->components->error($refusal->getMessage());

            return null;
        }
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
     * not read here at all: the writer reads it again under a row lock.
     */
    private function namedTenant(Tenant $prototype, TenantSelection $tenants): ?Tenant
    {
        $value = $this->argument('tenant');

        $selection = $tenants->select($prototype, [$value], [], 'Nothing was added.');

        if ($selection['refusal'] !== null) {
            $this->components->error($selection['refusal']);

            return null;
        }

        $id = $selection['ids'][0] ?? null;

        if ($id === null) {
            // Unreachable: a named selection either matches one tenant or
            // refuses. Fail closed rather than carry on with no tenant.
            $this->components->error('No tenant was selected, so nothing was added.');

            return null;
        }

        $tenant = $prototype->newQuery()->find($id);

        if (! $tenant instanceof Tenant) {
            $this->components->error(sprintf(
                'Tenant [%d] is no longer there, so nothing was added.',
                $id,
            ));

            return null;
        }

        return $tenant;
    }

    /**
     * The identity id asked for, or null when the argument is not an id.
     *
     * Whether that id names a row is **not** checked here: the foreign key
     * decides, which is the reading {@see AddIdentityMembership} gives for
     * having no pre-check. What is checked is that the value is an id at all,
     * because `(int) 'alpha'` is 0 and would otherwise be sent to the database
     * as a row that cannot exist.
     *
     * **The value is never echoed back**, unlike the account type
     * `ots:create-identity` quotes. The commonest way to get this argument
     * wrong is to pass an email address, so the refusal that quoted it would
     * print an address into a terminal and a CI log — which is exactly what
     * rule 11 and decision 0017 forbid, and a refusal is not the place to
     * discover that. The one thing said about the value is whether it holds an
     * `@`, because an operator who typed an address needs to be told that an
     * address is never an argument here; that is a yes or no about one
     * character, not the value.
     */
    private function identityId(#[SensitiveParameter] string $value): ?int
    {
        if (ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        $this->components->error(
            'The identity argument is an id, and what was passed is not one. '
            .(str_contains($value, '@')
                ? 'It looks like an email address, and an address is never passed as an argument: an argument is '
                    .'written to the shell history and is visible in the process list, and an address is treated '
                    .'as encrypted data (decision 0017). It is not repeated here for the same reason. '
                : '')
            .'Omit the argument to be asked for the email address instead, or pass the id ots:create-identity '
            .'printed. Nothing was added.',
        );

        return null;
    }

    /**
     * The normalised address, or null when it was refused.
     *
     * The same checks, in the same order, that `ots:create-identity` runs, from
     * the same pure function: {@see EmailAddressInput} is where they live, and
     * this turns a refusal into a sentence. The value is never quoted back in a
     * refusal — only, for one case, its length.
     *
     * A non-interactive run is refused **here** rather than at the top of the
     * command, because this is the only path that needs a terminal.
     *
     * The match has no arm for a null refusal and needs none: an input that is
     * not acceptable always carries one, which `isAcceptable()` asserts for the
     * analyser as well as for a reader.
     */
    private function address(): ?string
    {
        if (! $this->input->isInteractive()) {
            $this->error(
                'ots:add-identity-membership needs an interactive terminal when no identity id is given: the '
                .'email address is prompted for rather than passed as an argument, because an argument would be '
                .'written to the shell history and visible in the process list, and an identity\'s address is '
                .'treated as encrypted data (decision 0017). Pass the identity id instead, or run this in an '
                .'interactive terminal. Automation inside core calls '
                .'OpenTibbStack\Core\Identity\AddIdentityMembership directly. App code cannot: it is a core '
                .'internal and is unreachable from App (decision 0014 section 4).',
            );

            return null;
        }

        $answer = $this->ask('Email address');

        $input = EmailAddressInput::of(is_string($answer) ? $answer : '');

        if ($input->isAcceptable()) {
            return $input->address;
        }

        $this->components->error(match ($input->refusal) {
            EmailAddressRefusal::Blank => 'An email address is required and none was given, so nothing was '
                .'added.',
            EmailAddressRefusal::Encoding => 'That address is not valid UTF-8, so nothing was added. Nothing '
                .'about it is shown back, because an address is treated as encrypted data (decision 0017).',
            EmailAddressRefusal::Whitespace => 'That address contains whitespace or a control character, so '
                .'nothing was added. An address has none, and some of them — a non-breaking space, a '
                .'zero-width space — are invisible in a terminal, so check what was pasted.',
            EmailAddressRefusal::TooLong => sprintf(
                'That address is %d characters after normalisation and the column holds %d, so nothing was '
                .'added. The address itself is not reported: it is treated as encrypted data '
                .'(decision 0017).',
                $input->length,
                EmailAddressInput::MAX_LENGTH,
            ),
            EmailAddressRefusal::Shape => 'That address does not look like an email address, so nothing was '
                .'added. OTS accepts ASCII addresses only in Phase 2: an internationalised local part or an '
                .'internationalised domain in its Unicode form is refused here, which is a recorded limit and '
                .'not a defect (see skeleton/README.md).',
        });

        return null;
    }
}

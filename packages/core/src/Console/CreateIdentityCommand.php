<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\EmailAddressInput;
use OpenTibbStack\Core\Identity\EmailAddressRefusal;
use OpenTibbStack\Core\Identity\IdentityCreationRefused;

/**
 * Creates one central identity (Phase 2 deliverable 1, task T2a).
 *
 * The operator's way in to {@see CreateIdentity}, which is where the write, the
 * transaction and the audit entry live. This file is about the conversation:
 * what is asked for, what is shown back, and what is never shown back.
 *
 * ## The address is prompted for, never passed as an argument
 *
 * `identities.email` is classified `encrypted + searchable` (decision 0017), and
 * a command-line value is written to the shell's history file and is visible in
 * the process list to every account on the machine. So the address is asked for
 * interactively and is never echoed back afterwards: the confirmation line names
 * the account by `id` and by account type.
 *
 * That is the argument `ots:create-tenant` makes for the practice name, and it
 * has the same consequence — this command refuses to run with
 * `--no-interaction`, because there would be no way to supply an address.
 * Automation inside core calls {@see CreateIdentity} directly; `App\*` code
 * cannot, because that class is a core internal and is unreachable from every
 * `App` layer (decision 0014 section 4).
 *
 * ## The account type is an argument, and is required
 *
 * The column is NOT NULL with no default and the type is tier C — "unlike the
 * email beside it, this value is safe in a log line, an exception message and a
 * committed fixture" — so it is an ordinary argument, echoed back on success and
 * quoted back when it is not one of the four. Omitting it is refused by Symfony
 * before any code here runs; naming something that is not one of the four is
 * refused below, with the four values listed, in the shape
 * {@see SetTenantStateCommand} uses for a tenant state.
 *
 * It is resolved and stated on the server and written once. Changing an account
 * type is not a supported operation in Phase 2, and the model refuses it.
 *
 * ## What is printed
 *
 * The id, the account type, and that there is no password and no membership.
 * **Never the address**, in a success line or in a refusal: a terminal is
 * scrollback and CI output, which is the kind of place rule 11 names. A
 * duplicate is reported by the existing row's `id`. The one measurement that may
 * be shown about a refused address is its length, because that is the thing the
 * operator has to change.
 *
 * ## What this command does not do
 *
 * No membership — `ots:add-identity-membership` is task T2b, and an identity
 * created here belongs to no practice. No password, no MFA, no sign-in: an
 * identity created here cannot sign in until task T9 ships central sign-in and a
 * way to set a first password.
 */
final class CreateIdentityCommand extends Command
{
    protected $signature = 'ots:create-identity
        {type : The account type: platform-admin, practice-user, patient or third-party}';

    protected $description = 'Create a central identity with no password and no tenant membership, audited centrally';

    public function handle(CreateIdentity $create): int
    {
        if (! $this->input->isInteractive()) {
            $this->error(
                'ots:create-identity needs an interactive terminal: the email address is prompted for rather '
                .'than passed as an argument, because an argument would be written to the shell history and '
                .'visible in the process list, and an identity\'s address is treated as encrypted data '
                .'(decision 0017). Automation inside core calls '
                .'OpenTibbStack\Core\Identity\CreateIdentity directly. App code cannot: it is a core internal '
                .'and is unreachable from App (decision 0014 section 4), so creating an identity from outside '
                .'core means running this command in an interactive terminal.',
            );

            return self::FAILURE;
        }

        // Before the prompt, deliberately: there is no point asking a person to
        // type an address for an account type that does not exist.
        $type = $this->accountType();

        if ($type === null) {
            return self::FAILURE;
        }

        $address = $this->address();

        if ($address === null) {
            return self::FAILURE;
        }

        try {
            $identity = $create->create($address, $type);
        } catch (IdentityCreationRefused $refusal) {
            $this->components->error($refusal->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Identity [%d] created as [%s], with no password and no tenant membership. It cannot sign in yet: '
            .'central sign-in and credentials arrive with task T9.',
            $identity->id,
            $type->value,
        ));

        return self::SUCCESS;
    }

    /**
     * The account type asked for, or null when it is not one of the four.
     */
    private function accountType(): ?AccountType
    {
        $value = $this->argument('type');

        $type = AccountType::tryFrom($value);

        if ($type instanceof AccountType) {
            return $type;
        }

        // The typed value is echoed back, unlike the address: an account type is
        // tier C (decision 0005) and is safe in a terminal, a log line and a
        // committed fixture.
        $this->components->error(sprintf(
            'There is no account type [%s]. The types are: %s (decision 0004). Nothing was created.',
            $value,
            implode(', ', array_map(
                static fn (AccountType $known): string => $known->value,
                AccountType::cases(),
            )),
        ));

        return null;
    }

    /**
     * The normalised address, or null when it was refused.
     *
     * The value is never quoted back in a refusal — only, for one case, its
     * length. {@see EmailAddressInput} is where the checks and their order live;
     * this turns a refusal into a sentence.
     *
     * The match has no arm for a null refusal and needs none: an input that is
     * not acceptable always carries one, which `isAcceptable()` asserts for the
     * analyser as well as for a reader.
     */
    private function address(): ?string
    {
        $answer = $this->ask('Email address');

        $input = EmailAddressInput::of(is_string($answer) ? $answer : '');

        if ($input->isAcceptable()) {
            return $input->address;
        }

        $this->components->error(match ($input->refusal) {
            EmailAddressRefusal::Blank => 'An email address is required and none was given, so nothing was '
                .'created.',
            EmailAddressRefusal::Encoding => 'That address is not valid UTF-8, so nothing was created. Nothing '
                .'about it is shown back, because an address is treated as encrypted data (decision 0017).',
            EmailAddressRefusal::Whitespace => 'That address contains whitespace or a control character, so '
                .'nothing was created. An address has none, and some of them — a non-breaking space, a '
                .'zero-width space — are invisible in a terminal, so check what was pasted.',
            EmailAddressRefusal::TooLong => sprintf(
                'That address is %d characters after normalisation and the column holds %d, so nothing was '
                .'created. The address itself is not reported: it is treated as encrypted data '
                .'(decision 0017).',
                $input->length,
                EmailAddressInput::MAX_LENGTH,
            ),
            EmailAddressRefusal::Shape => 'That address does not look like an email address, so nothing was '
                .'created. OTS accepts ASCII addresses only in Phase 2: an internationalised local part or an '
                .'internationalised domain in its Unicode form is refused here, which is a recorded limit and '
                .'not a defect (see skeleton/README.md).',
        });

        return null;
    }
}

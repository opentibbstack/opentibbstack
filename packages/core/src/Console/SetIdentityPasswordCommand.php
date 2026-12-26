<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use OpenTibbStack\Core\Identity\IdentityPasswordRefused;
use OpenTibbStack\Core\Identity\PasswordInput;
use OpenTibbStack\Core\Identity\PasswordRefusal;
use OpenTibbStack\Core\Identity\SetIdentityPassword;

/**
 * Gives one identity its password (Phase 2 deliverable 3, task T9).
 *
 * The operator's way in to {@see SetIdentityPassword}, which is where the write,
 * the transaction and the audit entry live. This file is about the
 * conversation: what is asked for, what is shown back, and what is never shown
 * back.
 *
 * ## The identity is named by id, and the password is prompted for twice
 *
 * The id is an ordinary argument: it is tier C (decision 0005), it is safe in a
 * shell history file and in the process list, and it is what
 * `ots:create-identity` prints. Taking the id rather than the address means this
 * command never handles an address at all — strictly better than
 * `ots:create-identity`, which has to prompt for one.
 *
 * The password is asked for with {@see Command::secret()}, twice, and the two
 * answers must match. It is never an argument, for the reason an address is
 * never one, and more so: a credential in a shell history file is a credential
 * anybody with that account can read later.
 *
 * **The hidden-input fallback is switched off.** `secret()` defaults to
 * `$fallback = true`, which means that on a terminal where Symfony cannot hide
 * the response it asks again *with the value echoing*. That is not an acceptable
 * fallback for a password, so this command passes `false` and the attempt fails
 * loudly instead. On Windows, Symfony hides input by running
 * `vendor/symfony/console/Resources/bin/hiddeninput.exe`; elsewhere it uses
 * `stty -echo`.
 *
 * Like `ots:create-identity`, it refuses to run with `--no-interaction`: there
 * would be no way to supply the password.
 *
 * ## What is printed
 *
 * The identity's id, and that it may now sign in as far as its password goes.
 * **Never the password, never a hash, never the address**, and never whether
 * the account already had a password — that is a fact about somebody's
 * credential, and no deliverable needs an operator to be told it in passing. A
 * refused password is reported by its {@see PasswordRefusal} case and, where the
 * case is about length, by the measurement the operator has to change.
 *
 * ## It ends every pending sign-in for the account (task T14)
 *
 * Decision 0023 sections 7 and 8. Setting a password raises the account's
 * credential version, which refuses every pending second-factor session opened
 * before this moment, and discards an **unconfirmed** authenticator enrolment,
 * because whoever held the old password may have been shown that secret. A
 * confirmed factor is untouched: removing one is `ots:reset-identity-factors`'s
 * job. The success line says both, without saying whether either happened to be
 * the case — it is written in the general.
 *
 * ## What this command does not do
 *
 * It is not a password reset: there is no self-service reset in OTS, and no
 * Phase 2 deliverable asks for one. It sets no MFA factor and creates no recovery
 * codes, so an identity whose password is set here still has to enrol a second
 * factor and create a code set at its next sign-in before it can finish one.
 */
final class SetIdentityPasswordCommand extends Command
{
    protected $signature = 'ots:set-identity-password
        {id : The identity id, as printed by ots:create-identity}';

    protected $description = 'Set one central identity\'s password, prompted at the terminal, audited centrally';

    public function handle(SetIdentityPassword $set): int
    {
        if (! $this->input->isInteractive()) {
            $this->error(
                'ots:set-identity-password needs an interactive terminal: the password is prompted for rather '
                .'than passed as an argument, because an argument would be written to the shell history and '
                .'visible in the process list. There is no non-interactive form, and automation that needs one '
                .'needs a decision first: a credential written by a script is a credential stored somewhere.',
            );

            return self::FAILURE;
        }

        $identityId = $this->identityId();

        if ($identityId === null) {
            return self::FAILURE;
        }

        $password = $this->password();

        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $identity = $set->set($identityId, $password);
        } catch (IdentityPasswordRefused $refusal) {
            $this->components->error($refusal->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Identity [%d] now has a password. Any sign-in that was half finished with the old password has '
            .'to start again, and an authenticator setup that was shown but never confirmed was discarded '
            .'with it. A second factor is still mandatory for practice users and platform admins, and so is '
            .'a set of recovery codes.',
            $identity->id,
        ));

        return self::SUCCESS;
    }

    /**
     * The id asked for, or null when it is not a positive integer.
     *
     * Checked here rather than left to the database: `find('twelve')` is a
     * query with a nonsense binding, and a reader of the error would be told
     * about an identity rather than about what they typed.
     */
    private function identityId(): ?int
    {
        $value = $this->argument('id');

        // ctype_digit() refuses an empty string, a sign, a decimal point and
        // anything with a space in it, so the only digits-only value left to
        // exclude is zero: there is no identity 0.
        if (ctype_digit($value) && $value !== '0') {
            return (int) $value;
        }

        $this->components->error(sprintf(
            'An identity id is a positive whole number; [%s] is not. ots:create-identity prints the id of the '
            .'account it creates.',
            $value,
        ));

        return null;
    }

    /**
     * The password, asked for twice, or null when it was refused.
     *
     * The value is never echoed and never quoted back in a refusal — only, for
     * the two length cases, the measurement the operator has to change.
     *
     * The match has no arm for a null refusal and needs none: an input that is
     * not acceptable always carries one, which `isAcceptable()` asserts for the
     * analyser as well as for a reader.
     */
    private function password(): ?string
    {
        // fallback: false. See the class docblock: the default fallback asks
        // again with the value echoing, which is not a fallback for a password.
        $answer = $this->secret('Password', false);

        $input = PasswordInput::of(is_string($answer) ? $answer : '');

        if (! $input->isAcceptable()) {
            $this->components->error(match ($input->refusal) {
                PasswordRefusal::Blank => 'A password is required and none was typed, so nothing was changed.',
                PasswordRefusal::Encoding => 'That password is not valid UTF-8, so nothing was changed. '
                    .'Nothing about it is shown back: it is a credential.',
                PasswordRefusal::Nul => 'That password holds a NUL byte, so nothing was changed. Nothing '
                    .'types one by hand, so check what was pasted.',
                PasswordRefusal::TooShort => sprintf(
                    'That password is %d characters and the shortest allowed is %d, so nothing was changed. '
                    .'Length is the only rule in Phase 2; the rest of the password rules arrive with login '
                    .'protection.',
                    $input->characters,
                    PasswordInput::MIN_CHARACTERS,
                ),
                PasswordRefusal::TooLong => sprintf(
                    'That password is %d bytes and bcrypt compares the first %d, so nothing was changed. '
                    .'Everything past that would be ignored, which is worse than refusing it.',
                    $input->bytes,
                    PasswordInput::MAX_BYTES,
                ),
            });

            return null;
        }

        $again = $this->secret('Password again', false);

        if (! hash_equals($input->password, is_string($again) ? $again : '')) {
            // hash_equals rather than ===, because the two values are a
            // credential and its confirmation. It is not a timing-sensitive
            // comparison in any real sense — the person typed both — but
            // comparing credentials with === is the habit that matters.
            $this->components->error(
                'The two passwords do not match, so nothing was changed. Nothing about either is shown back.',
            );

            return null;
        }

        return $input->password;
    }
}

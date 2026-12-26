<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use OpenTibbStack\Core\Identity\EmailAddressInput;
use OpenTibbStack\Core\Identity\IdentityFactorsResetRefused;
use OpenTibbStack\Core\Identity\ResetIdentityFactors;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Takes one account's second factors away (Phase 2 deliverable 5, decision 0023
 * section 9, task T14).
 *
 * The operator's way in to {@see ResetIdentityFactors}, which owns the write, the
 * lock, the transaction and the audit entry. This file is about the
 * conversation: what is asked for, what is shown back, and what is never shown
 * back.
 *
 * It is the answer to a debt decisions 0020 and 0021 both record — "no operator
 * command clears a factor", and "an installation that turns passkeys off while an
 * identity holds only passkeys leaves that person unable to complete sign-in
 * without an operator".
 *
 * ## The identity is named by id, or by a hidden address prompt
 *
 * `--id` is what an operator normally passes: an id is tier C (decision 0005), is
 * safe in a shell history file and in the process list, and is what
 * `ots:create-identity` prints. **With `--id` the address is not asked for at
 * all.**
 *
 * Without it the address is prompted for, with {@see Command::secret()} rather
 * than `ask()` — unlike `ots:create-identity`, which echoes what is typed. An
 * operator running a reset is usually reading an address off a ticket, often on a
 * shared screen, and an address is treated as encrypted data (decision 0017). The
 * echoing fallback is switched off for the reason `ots:set-identity-password`
 * gives: `secret()` defaults to asking again *with the value echoing* on a
 * terminal where Symfony cannot hide it, which is not a fallback for a value that
 * must not be shown.
 *
 * There is **no address option**. A value on the command line is in the shell
 * history and in the process list, which is the whole reason the prompt exists.
 *
 * An address that matches no account is refused with the same sentence as one
 * that is not an address, so a terminal's scrollback is not an
 * account-existence oracle.
 *
 * ## A reason is required, and the confirmation is the id retyped
 *
 * Decision 0007 requires a reason for an action of this kind. `--reason` is what
 * automation would pass and the prompt is preferred for a person, because an
 * option value is written to the shell history and is visible in the process list
 * while the command runs — `ots:set-tenant-state`'s shape, kept literally.
 *
 * The confirmation is the **identity id, retyped**, and not `YES`. The one
 * mistake worth catching here is resetting the wrong account, and only retyping
 * the id catches it.
 *
 * Like `ots:create-identity` and `ots:set-identity-password`, it refuses to run
 * with `--no-interaction`: there would be no way to confirm, and on the address
 * path no way to supply one.
 *
 * ## What is printed
 *
 * Before the prompt, the counts that are about to go. Afterwards, the id and the
 * counts that actually went. **Never the address, never a device label, never a
 * credential id and never a recovery code.** The summary and the audited counts
 * can differ, and the audit entry is the record: see
 * {@see ResetIdentityFactors::reset()}.
 *
 * ## What this command does not do
 *
 * It sets no new password — the account is left with none, deliberately, so that
 * nobody holding the old one can sign in — and an operator hands over a new one
 * with `ots:set-identity-password`. It cannot end a session that is **already
 * signed in**: Phase 2 has no session index and no sign-out everywhere, which is
 * deliverable 13 (task T17), and MASTERPLAN carries that as an open item. What it
 * does close is every *pending* session for the account, by raising the
 * credential version.
 */
final class ResetIdentityFactorsCommand extends Command
{
    /**
     * The longest reason that is stored, as `ots:set-tenant-state` sets it and
     * for the same reason: the column is an encrypted `text`, encryption inflates
     * what it is given, and a reason is a sentence from an operator rather than a
     * document.
     */
    public const int MAX_REASON_LENGTH = 1000;

    protected $signature = 'ots:reset-identity-factors
        {--id= : The identity id, as printed by ots:create-identity. Without it, the address is prompted for}
        {--reason= : Why. Required. Prompted for when this is an interactive terminal}';

    protected $description = 'Remove one identity\'s second factors and recovery codes, with a reason, audited centrally';

    public function handle(ResetIdentityFactors $reset): int
    {
        if (! $this->input->isInteractive()) {
            $this->error(
                'ots:reset-identity-factors needs an interactive terminal: the reset is confirmed by typing '
                .'the identity id back, and without --id the address is prompted for rather than passed as an '
                .'option, because an option value is written to the shell history and is visible in the '
                .'process list. There is no non-interactive form, and automation that needs one needs a '
                .'decision first: removing somebody\'s second factor without a person watching is not an '
                .'operation this platform offers.',
            );

            return self::FAILURE;
        }

        $identityId = $this->identityId();

        if ($identityId === null) {
            return self::FAILURE;
        }

        // Read before the reason prompt and before the lock, so it is a courtesy
        // and not a fact this run acts on: the audited counts come from the
        // DELETEs themselves.
        $summary = $reset->summarise($identityId);

        $this->components->info(sprintf(
            'Identity [%d] holds %d authenticator, %d passkeys and %d unused recovery codes. All of them go, '
            .'and the password is removed with them.',
            $identityId,
            $summary['totp'],
            $summary['passkeys'],
            $summary['recovery_codes'],
        ));

        $reason = $this->reason();

        if ($reason === null) {
            return self::FAILURE;
        }

        if (! $this->confirmed($identityId)) {
            return self::FAILURE;
        }

        try {
            $counts = $reset->reset($identityId, $reason);
        } catch (IdentityFactorsResetRefused $refusal) {
            $this->components->error($refusal->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Identity [%d] reset: %d authenticator, %d passkeys and %d recovery codes removed, and the '
            .'password taken away. Give it a new password with ots:set-identity-password; the person enrols a '
            .'second factor again at their next sign-in. A session that is already signed in is not ended by '
            .'this: sign-out everywhere is task T17.',
            $identityId,
            $counts['totp'],
            $counts['passkeys'],
            $counts['recovery_codes'],
        ));

        return self::SUCCESS;
    }

    /**
     * The identity to reset, or null when it was refused.
     *
     * `--id` wins and the address is then never asked for. Without it the address
     * is prompted for, hidden, and resolved on the server through the one
     * normalisation (decision 0017).
     */
    private function identityId(): ?int
    {
        $option = $this->option('id');

        if (is_string($option) && $option !== '') {
            // ctype_digit() refuses an empty string, a sign, a decimal point and
            // anything with a space in it, so the only digits-only value left to
            // exclude is zero: there is no identity 0.
            if (! ctype_digit($option) || $option === '0') {
                $this->components->error(sprintf(
                    'An identity id is a positive whole number; [%s] is not. Nothing was reset. '
                    .'ots:create-identity prints the id of the account it creates.',
                    $option,
                ));

                return null;
            }

            return (int) $option;
        }

        return $this->identityIdByAddress();
    }

    /**
     * The identity behind a prompted address, or null.
     *
     * One sentence for every refusal — a blank answer, a value that is not an
     * address and an address no account holds — because a different sentence per
     * cause turns a terminal into an account-existence oracle. The address itself
     * is never quoted back.
     */
    private function identityIdByAddress(): ?int
    {
        // fallback: false. See the class docblock: the default fallback asks
        // again with the value echoing, which is not a fallback for an address.
        $answer = $this->secret('Email address', false);

        $input = EmailAddressInput::of(is_string($answer) ? $answer : '');

        $identity = $input->isAcceptable()
            ? Identity::forEmail($input->address)->first()
            : null;

        if (! $identity instanceof Identity) {
            $this->components->error(
                'No account was found for that address, so nothing was reset. Nothing about the address is '
                .'shown back, because an address is treated as encrypted data (decision 0017), and this '
                .'answer is the same whether the address is one this platform would accept at all. Pass --id '
                .'instead when you have the id.',
            );

            return null;
        }

        return $identity->id;
    }

    /**
     * The reason, from the option or from a prompt, or null when there is none.
     */
    private function reason(): ?string
    {
        $option = $this->option('reason');
        $reason = trim(is_string($option) ? $option : '');

        if ($reason === '') {
            $answer = $this->ask('Reason for this reset');

            $reason = trim(is_string($answer) ? $answer : '');
        }

        if ($reason === '') {
            $this->components->error(
                'A reason is required and none was given, so nothing was reset. Decision 0007: an action of '
                .'this kind is audited with the reason it was taken for. Pass --reason, or answer the prompt — '
                .'the prompt is preferred, because an option value is written to the shell history and is '
                .'visible in the process list.',
            );

            return null;
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            $this->components->error(sprintf(
                'That reason is %d characters and the limit is %d, so nothing was reset. A reason is a '
                .'sentence, not a document; the detail belongs in the ticket it names.',
                mb_strlen($reason),
                self::MAX_REASON_LENGTH,
            ));

            return null;
        }

        return $reason;
    }

    /**
     * Whether the operator typed the identity id back.
     *
     * Not a yes-or-no confirmation: see the class docblock. The id is the one
     * thing a wrong-account mistake gets wrong.
     */
    private function confirmed(int $identityId): bool
    {
        $answer = $this->ask(sprintf('Type the identity id [%d] to confirm this reset', $identityId));

        if (trim(is_string($answer) ? $answer : '') === (string) $identityId) {
            return true;
        }

        $this->components->error(
            'That is not the identity id that was asked for, so nothing was reset. Nothing about the account '
            .'has changed: its authenticator, its passkeys, its recovery codes and its password are all '
            .'exactly as they were.',
        );

        return false;
    }
}

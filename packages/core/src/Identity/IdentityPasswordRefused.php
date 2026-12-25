<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use RuntimeException;
use Throwable;

/**
 * Setting an identity's password stopped, and the stored credential is
 * unchanged (Phase 2 deliverable 3, task T9).
 *
 * The message is written for the operator who just ran
 * `ots:set-identity-password`. It names the identity by `id` and says nothing
 * else about it: never the address (decision 0017), never the password, never a
 * hash, and never whether the account already had one — which is a fact about
 * somebody's credential and not an operator's business to be told in passing.
 *
 * The previous exception is never a `QueryException`, for the reason
 * {@see IdentityCreationRefused} gives in full: the driver's own message for a
 * key violation on this table is built out of an email address.
 *
 * Internal (decision 0014 sections 2 and 3): thrown by
 * {@see SetIdentityPassword} and caught by
 * `OpenTibbStack\Core\Console\SetIdentityPasswordCommand`, both `CoreInternal`,
 * and nothing outside core can reach the thrower at all.
 */
final class IdentityPasswordRefused extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly IdentityPasswordRefusal $refusal,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    /**
     * No identity holds that id.
     */
    public static function unknownIdentity(int $identityId): self
    {
        return new self(
            sprintf(
                'There is no identity [%d], so no password was set. An identity is named by its id here '
                .'rather than by its address, because an address is treated as encrypted data '
                .'(decision 0017); ots:create-identity prints the id of the account it creates.',
                $identityId,
            ),
            IdentityPasswordRefusal::UnknownIdentity,
        );
    }

    /**
     * The value is not storable, caught by the writer's own second check.
     *
     * The refusal case is named and the value never is.
     */
    public static function passwordRefused(int $identityId, PasswordRefusal $refusal): self
    {
        return new self(
            sprintf(
                'The password offered for identity [%d] was refused [%s], so it is unchanged. The value '
                .'itself is never reported: it is a credential.',
                $identityId,
                $refusal->value,
            ),
            IdentityPasswordRefusal::PasswordRefused,
        );
    }

    /**
     * The transaction failed, so nothing was written.
     *
     * `$diagnosis` is `DriverDiagnosis::of()`'s carrier: a SQLSTATE and a driver
     * error number, never the driver's own message and never the statement.
     */
    public static function writeFailed(int $identityId, RuntimeException $diagnosis): self
    {
        return new self(
            sprintf(
                'The password for identity [%d] could not be written, so it is unchanged. %s',
                $identityId,
                $diagnosis->getMessage(),
            ),
            IdentityPasswordRefusal::WriteFailed,
            $diagnosis,
        );
    }
}

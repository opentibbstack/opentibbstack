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
 * Resetting an identity's second factors stopped, and nothing changed (Phase 2
 * deliverable 5, decision 0023 section 9, task T14).
 *
 * The message is written for the operator who just ran
 * `ots:reset-identity-factors`. It names the identity by `id` and says nothing
 * else about it: never the address (decision 0017), never a device label, never a
 * credential id and never a recovery code.
 *
 * Every case means **the account is exactly as it was**: the factors, the
 * recovery codes, the password and the credential version are one landlord
 * transaction, so either all of it landed or none of it did.
 *
 * The previous exception is never a `QueryException`, for the reason
 * {@see IdentityCreationRefused} gives in full: the driver's own message for a
 * key violation on this table is built out of an email address.
 *
 * Internal (decision 0014 sections 2 and 3): thrown by
 * {@see ResetIdentityFactors} and caught by
 * `OpenTibbStack\Core\Console\ResetIdentityFactorsCommand`, both `CoreInternal`.
 */
final class IdentityFactorsResetRefused extends RuntimeException
{
    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    /**
     * No identity holds that id, or the row went away under the lock.
     */
    public static function unknownIdentity(int $identityId): self
    {
        return new self(sprintf(
            'There is no identity [%d], so nothing was reset. An identity is named by its id here rather '
            .'than by its address, because an address is treated as encrypted data (decision 0017); '
            .'ots:create-identity prints the id of the account it creates.',
            $identityId,
        ));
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
                'The factors for identity [%d] could not be reset, so the account is unchanged: its '
                .'authenticator, its passkeys, its recovery codes and its password are all exactly as they '
                .'were. %s',
                $identityId,
                $diagnosis->getMessage(),
            ),
            $diagnosis,
        );
    }
}

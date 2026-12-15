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
 * Creating a central identity stopped, and no row exists (Phase 2 deliverable 1,
 * task T2a).
 *
 * The message is written for the operator who just ran `ots:create-identity`:
 * why it stopped, and — for the commonest cause by far — which existing row they
 * collided with.
 *
 * ## No address, in the message or in the chain
 *
 * An identity is named by `id`. The address is classified `encrypted +
 * searchable` (decision 0017) and an exception message is exactly the kind of
 * place it must not reach (AGENTS.md rule 11), so **a duplicate is reported by
 * row id and never by address** — which is the obligation the identities
 * migration and `IdentityEmailUniquenessTest` record against this task.
 *
 * The previous exception is never the `QueryException` either. MySQL's message
 * for error 1062 is built out of the value that collided, and on `identities`
 * that value *is* the address — T12b's binding masking does not touch the
 * driver's own reason, only the bindings Laravel substitutes. So
 * {@see CreateIdentity} replaces it with
 * `OpenTibbStack\Core\Database\DriverDiagnosis`, which carries a SQLSTATE and a
 * driver error number and nothing else, and which builds a fresh exception so the
 * original cannot be reached back through `getPrevious()`.
 *
 * ## Internal, and deliberately not in `Core\Exceptions`
 *
 * This is thrown by {@see CreateIdentity} and caught by
 * `OpenTibbStack\Core\Console\CreateIdentityCommand`, both `CoreInternal`, and
 * nothing else names it (decision 0014 sections 2 and 3). An application cannot
 * reach the thrower at all — `CreateIdentity` is a core internal and is
 * unreachable from every `App` layer — so there is no caller outside core with
 * anything to catch, and publishing the exception would freeze a Phase 2 shape
 * for identity creation as versioned surface.
 *
 * `OpenTibbStack\Core\Exceptions\AccountTypeIsSetOnce` is the deliberate
 * contrast and stays published: the published `Identity` model throws it, so an
 * application that saves a model it owns can meet it and must be able to catch
 * it by name.
 */
final class IdentityCreationRefused extends RuntimeException
{
    /**
     * @param  int|null  $existingId  The identity that already holds the
     *                                address, when that is why this was
     *                                refused. Null otherwise.
     */
    private function __construct(
        string $message,
        public readonly IdentityCreationRefusal $refusal,
        public readonly ?int $existingId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    /**
     * The address is already an identity's.
     *
     * The unique index is what refused the insert; the row is looked up
     * afterwards so that the operator is told which identity they collided with.
     * `$existingId` is null only when that row had gone again by the time it was
     * read, which is a race. Nothing was written either way.
     */
    public static function duplicateEmail(?int $existingId): self
    {
        return new self(
            $existingId === null
                ? 'An identity with that address already exists, so nothing was created. Its row could not be '
                    .'read back, so it cannot be named here; the address itself is never reported, because it '
                    .'is treated as encrypted data (decision 0017).'
                : sprintf(
                    'An identity with that address already exists, as identity [%d], so nothing was created. '
                    .'One identity per person (decision 0004). The address itself is never reported, because '
                    .'it is treated as encrypted data (decision 0017).',
                    $existingId,
                ),
            IdentityCreationRefusal::DuplicateEmail,
            $existingId,
        );
    }

    /**
     * The transaction failed for some other reason, so nothing was written.
     *
     * `$diagnosis` is `DriverDiagnosis::of()`'s carrier: a SQLSTATE and a driver
     * error number, never the driver's own message and never the statement. Its
     * sentence is appended to this message so that an operator diagnosing an
     * outage has the pair in front of them without reading a stack trace.
     */
    public static function writeFailed(RuntimeException $diagnosis): self
    {
        return new self(
            'The identity row could not be written, so nothing was created. '.$diagnosis->getMessage(),
            IdentityCreationRefusal::WriteFailed,
            null,
            $diagnosis,
        );
    }
}

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use OpenTibbStack\Core\Enums\TenantState;
use RuntimeException;
use Throwable;

/**
 * Adding a membership stopped, and no row exists (Phase 2 deliverable 1,
 * task T2b).
 *
 * The message is written for the operator who just ran
 * `ots:add-identity-membership`: why it stopped, and — for the commonest cause
 * — which existing membership they collided with.
 *
 * ## No address, in the message or in the chain
 *
 * An identity is named by `id`, a membership by `id`, a tenant by `id` and by
 * subdomain. The address is classified `encrypted + searchable` (decision 0017)
 * and an exception message is exactly the kind of place it must not reach
 * (AGENTS.md rule 11), so **a refused prompt path says only that no identity
 * holds that address**, with nothing quoted back.
 *
 * The previous exception is never the `QueryException` either. MySQL's message
 * for error 1452 names the constraint and the referenced table, and its message
 * for 1062 is built out of the values that collided; on the identity side of
 * this row that is a record id, but the exception also carries the statement and
 * its connection details, and T12b's binding masking does not touch the driver's
 * own reason. So {@see AddIdentityMembership} replaces it with
 * `OpenTibbStack\Core\Database\DriverDiagnosis`, which carries a SQLSTATE and a
 * driver error number and nothing else, and which builds a fresh exception so
 * the original cannot be reached back through `getPrevious()`.
 *
 * ## Internal, and deliberately not in `Core\Exceptions`
 *
 * This is thrown by {@see AddIdentityMembership} and caught by
 * `OpenTibbStack\Core\Console\AddIdentityMembershipCommand`, both
 * `CoreInternal`, and nothing else names it (decision 0014 sections 2 and 3).
 * An application cannot reach the thrower at all, so there is no caller outside
 * core with anything to catch, and publishing the exception would freeze a
 * Phase 2 shape for memberships as versioned surface — which deliverable 11's
 * per-tenant suspension and deliverable 4's tenant picker both still have to be
 * free to change.
 *
 * This is the shape {@see IdentityCreationRefused} uses, for the reasons it
 * gives.
 */
final class MembershipRefused extends RuntimeException
{
    /**
     * @param  int|null  $existingMembershipId  The membership that already
     *                                          joins this pair, when that is
     *                                          why this was refused. Null
     *                                          otherwise.
     */
    private function __construct(
        string $message,
        public readonly MembershipRefusal $refusal,
        public readonly ?int $existingMembershipId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    /**
     * The pair is already a membership.
     *
     * The unique index over `identity_id` and `tenant_id` is what refused the
     * insert; the row is looked up afterwards so that the operator is told
     * which membership they collided with.
     * `$existingMembershipId` is null only when that row had gone again by the
     * time it was read, which is a race. Nothing was written either way.
     */
    public static function duplicateMembership(int $identityId, int $tenantId, ?int $existingMembershipId): self
    {
        return new self(
            $existingMembershipId === null
                ? sprintf(
                    'Identity [%d] already belongs to tenant [%d], so nothing was added. The existing membership '
                    .'row could not be read back, so it cannot be named here. One membership per identity per '
                    .'practice (decision 0004).',
                    $identityId,
                    $tenantId,
                )
                : sprintf(
                    'Identity [%d] already belongs to tenant [%d], as membership [%d], so nothing was added. One '
                    .'membership per identity per practice (decision 0004).',
                    $identityId,
                    $tenantId,
                    $existingMembershipId,
                ),
            MembershipRefusal::DuplicateMembership,
            $existingMembershipId,
        );
    }

    /**
     * The `identity` argument names a row that is not there.
     *
     * Found by the foreign key rather than by a read before the insert: the
     * reading {@see AddIdentityMembership} gives for having no pre-check at
     * all. With the tenant row read and locked inside the same transaction, a
     * missing parent can only be the identity.
     */
    public static function identityAbsent(int $identityId): self
    {
        return new self(
            sprintf(
                'There is no identity [%d], so nothing was added. An identity is created by ots:create-identity.',
                $identityId,
            ),
            MembershipRefusal::IdentityAbsent,
        );
    }

    /**
     * No identity holds the address that was typed.
     *
     * The address is not quoted back and neither is anything measured about it:
     * the one measurement {@see EmailAddressInput} permits a caller to report
     * is a character count for an address that was refused before any lookup
     * happened, and this one passed those checks.
     */
    public static function noIdentityForAddress(): self
    {
        return new self(
            'No identity holds that address, so nothing was added. The address itself is never reported, because '
            .'it is treated as encrypted data (decision 0017). An identity is created by ots:create-identity.',
            MembershipRefusal::IdentityAbsent,
        );
    }

    /**
     * The tenant row was gone by the time the lock was taken.
     *
     * The wording `ots:set-tenant-state` already uses for a tenant that is no
     * longer there, with this command's own last clause.
     */
    public static function tenantAbsent(int $tenantId): self
    {
        return new self(
            sprintf('Tenant [%d] is no longer there, so nothing was added.', $tenantId),
            MembershipRefusal::TenantAbsent,
        );
    }

    /**
     * The tenant's state does not permit a membership being added.
     *
     * The state is the one read under the lock, not the one the command printed
     * when it resolved the tenant. A state is tier C (decision 0005) and is
     * safe in a terminal, a log line and a committed fixture, unlike the
     * practice name beside it (decision 0015), which is never printed.
     */
    public static function tenantState(int $tenantId, TenantState $state): self
    {
        return new self(
            sprintf(
                'Tenant [%d] is in state [%s], so nothing was added. A membership may be added only to a practice '
                .'that is active or read-only: suspended is a notice page with no logins, and exited admits '
                .'nothing but the platform admin\'s exit tools (decision 0008).',
                $tenantId,
                $state->value,
            ),
            MembershipRefusal::TenantState,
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
            'The membership row could not be written, so nothing was added. '.$diagnosis->getMessage(),
            MembershipRefusal::WriteFailed,
            null,
            $diagnosis,
        );
    }
}

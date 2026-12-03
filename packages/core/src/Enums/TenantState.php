<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * The lifecycle state of a tenant (decision 0008, Phase 1 deliverable 7).
 *
 * Four states, and data is kept in every one of them. Decision 0008 forbids
 * deleting a tenant's data as a side effect of a state change, and forbids
 * crypto-shredding, so there is no "deleted" state here and there never will
 * be one without a proposal.
 *
 * What each state means:
 *
 *  - active: normal use.
 *  - read-only: every state-changing request is refused with a clear message.
 *    The platform admin moves a non-paying practice here before taking it
 *    offline, so that a practice is never cut off from patient records without
 *    warning.
 *  - suspended: a notice page. No logins, no API, no background jobs.
 *  - exited: no access except the platform admin's exit tools.
 *
 * The backed values are the wire format: they are what sits in the `state`
 * column of the landlord `tenants` table, so renaming one is a data migration
 * and, because this enum is published surface (decision 0014 section 2), a
 * proposal as well.
 *
 * This enum carries no behaviour on purpose. Deciding what a state permits is
 * enforcement, which has to happen on the server in one place per write path:
 * that is task T10 for the request and model paths, and task T11 for the
 * platform-admin commands that change a state. A convenience method here would
 * invite a caller to make that decision locally, which is exactly how a write
 * path ends up checked in the UI only.
 */
enum TenantState: string
{
    case Active = 'active';

    case ReadOnly = 'read-only';

    case Suspended = 'suspended';

    case Exited = 'exited';
}

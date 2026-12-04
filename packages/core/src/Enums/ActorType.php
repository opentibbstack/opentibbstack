<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * Who, or what, an audit entry is about (task T-A2, decision 0007).
 *
 * Every audit entry names an actor, because an entry nobody can be traced to
 * answers none of the questions the audit log exists to answer. Three kinds:
 *
 *  - cli: a human at a terminal running an Artisan command. The label is the
 *    operating-system account the process really runs as, which is the closest
 *    thing to an identity available before accounts exist (Phase 2).
 *  - system: the application acting on its own — a scheduled command, a queued
 *    job, a request with no authenticated user. No person to name.
 *  - user: an authenticated OTS account (Phase 2). The entry carries the
 *    account's id in `actor_id`, which is the handle every query uses.
 *
 * The backed values are the wire format: they sit in the `actor_type` column of
 * `landlord_audit`, so renaming one is a data migration, and because this enum
 * is published surface (decision 0014 section 2) it is also a proposal.
 *
 * ## The label is never plaintext
 *
 * An actor label can be a person's name. An operating-system account is often
 * `firstname.lastname`, and a Phase 2 account label would be a name outright.
 * So `landlord_audit.actor_label` is classified `encrypted`, not searchable,
 * and is written through `OpenTibbStack\Core\Casts\EncryptedText` whatever the
 * actor type is (decision 0016). The searchable handle is `actor_id`, which is
 * a record id and plain.
 *
 * This enum carries no behaviour. Deciding what an actor may do is access
 * control, which is Phase 2's job and belongs on the server next to the write
 * path it protects, not on a label in the audit log.
 */
enum ActorType: string
{
    case Cli = 'cli';

    case System = 'system';

    case User = 'user';
}

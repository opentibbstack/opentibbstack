<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * Why an identity's password was not set (Phase 2 deliverable 3, task T9).
 *
 * The vocabulary {@see IdentityPasswordRefused} and the tests share, in the
 * shape {@see IdentityCreationRefusal} sets.
 *
 * Every case means **the stored password is unchanged**. There is no case for a
 * partial write, because there is none to have: the update and its audit entry
 * are one landlord transaction, so either both landed or neither did.
 *
 * A password that failed {@see PasswordInput} is normally refused before the
 * writer is called at all — in the console command, where the person who typed
 * it is standing — so {@see PasswordRefused} is the writer's own second check
 * rather than the usual path. It exists because a credential writer is the wrong
 * place to assume somebody else remembered.
 *
 * Internal (decision 0014 sections 2 and 3).
 */
enum IdentityPasswordRefusal: string
{
    /**
     * There is no identity with that id.
     *
     * The operator is told the id they asked for, which is theirs already and
     * is tier C (decision 0005), and nothing else: not whether the id has ever
     * existed, and never an address.
     */
    case UnknownIdentity = 'unknown_identity';

    /**
     * The value is not a password this platform will store.
     *
     * The {@see PasswordRefusal} case is named in the message, because a slug
     * is not the value: "too short" tells the operator what to change and
     * reveals nothing about what was typed beyond the measurement the refusal is
     * about.
     */
    case PasswordRefused = 'password_refused';

    /**
     * The update, or its audit entry, could not be written.
     *
     * One case because they are one transaction. What the driver reported is
     * carried as a SQLSTATE and an error number and never as its own message:
     * MySQL builds a duplicate-key message out of the colliding value, and on
     * `identities` that value is an email address (AGENTS.md rules 11 and 12).
     */
    case WriteFailed = 'write_failed';
}

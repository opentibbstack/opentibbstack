<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * The leading verb of one SQL statement, as the statement policy reads it.
 *
 * The audit log is append-only (AGENTS.md rule 20) and the statement policy is
 * the application-layer half of enforcing that: it reads the verb of every
 * statement aimed at a protected table and refuses anything but a plain SELECT
 * or a plain INSERT. This enum is the vocabulary of that decision, and it
 * appears on the refusal, so it is published surface (decision 0014 section 2).
 *
 * It carries no behaviour. Which verbs a protected table permits belongs to
 * StatementRule, and which verbs a migration or a test run may add to that
 * belongs to the purpose it names, because those are policy; a convenience
 * method here would invite a caller to make the same decision somewhere else
 * and get a different answer.
 *
 * `Other` covers every verb nobody has had to name yet — SET, SHOW, DESCRIBE,
 * BEGIN and anything the server adds later. A protected table never permits it,
 * because the allow-lists name the verbs they permit rather than the verbs they
 * refuse.
 */
enum StatementVerb: string
{
    case Select = 'SELECT';
    case Insert = 'INSERT';
    case Update = 'UPDATE';
    case Delete = 'DELETE';
    case Replace = 'REPLACE';
    case Truncate = 'TRUNCATE';
    case Create = 'CREATE';
    case Drop = 'DROP';
    case Alter = 'ALTER';
    case Rename = 'RENAME';
    case Grant = 'GRANT';
    case Revoke = 'REVOKE';
    case Load = 'LOAD';
    case Handler = 'HANDLER';
    case Call = 'CALL';
    case Prepare = 'PREPARE';
    case Execute = 'EXECUTE';
    case Deallocate = 'DEALLOCATE';
    case Other = 'OTHER';

    /**
     * Read a verb from a bare SQL keyword.
     *
     * Anything unrecognised is `Other` rather than an exception: the policy has
     * to reach a decision about every statement the application runs, and a
     * verb it cannot name is one it refuses on a protected table, which is the
     * safe direction.
     */
    public static function fromKeyword(string $keyword): self
    {
        return self::tryFrom(strtoupper($keyword)) ?? self::Other;
    }
}

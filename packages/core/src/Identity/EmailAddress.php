<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use SensitiveParameter;

/**
 * The one normalisation an identity's email address passes through
 * (decision 0017, Phase 2 deliverable 1).
 *
 * Decision 0017 requires one normalisation function used for every lookup, and
 * it requires it for a reason that only becomes visible in Phase 3: the email
 * column is plain with a unique index through Phase 2, and Phase 3 replaces that
 * index with a keyed hash of the *normalised* address. A keyed hash has no
 * collation, so whatever the Phase 2 lookup folds is what the Phase 3 hash must
 * fold, and if the two ever disagree an existing account stops being findable.
 * That is the one failure in the Phase 3 migration that locks a user out
 * silently, so the folding lives in one function from the first day the column
 * exists rather than being discovered later in two places.
 *
 * It is also why the Phase 2 behaviour must not be left to the database.
 * `skeleton/config/database.php` reads the landlord charset and collation from
 * the environment, so a deployment that sets a `_bin` or `_cs` collation gets a
 * case-sensitive unique index: two rows where there should be one, and a login
 * that resolves by exact case. The identities migration names the column's
 * collation explicitly to pin the index, and this function holds whatever the
 * environment says.
 *
 * ## What it does, and deliberately does not do
 *
 * Trim, then lowercase. Nothing else.
 *
 * It does **not** fold the local part's dots or strip a `+tag` suffix. Those are
 * one provider's routing conventions, not properties of an address: RFC 5321
 * leaves the local part's meaning to the receiving host, so `a.b@example.test`
 * and `ab@example.test` may be two people, and folding them would merge two
 * accounts into one identity. Under a unique index that is not a cosmetic
 * mistake — it is one person being refused an account because another person's
 * address folds onto theirs.
 *
 * Lowercasing the local part is, strictly, the same kind of assumption: RFC 5321
 * says the local part is case-sensitive. It is applied anyway because no
 * practical mail host treats it that way, because the configured
 * `utf8mb4_unicode_ci` index already behaves as though it were folded, and
 * because the alternative — a case-sensitive login — is the shape that produces
 * two accounts for one person. Dot and tag folding have neither of those
 * arguments behind them, which is the line between the two.
 *
 * ## No validation here
 *
 * This normalises; it does not decide whether an address is well formed. Input
 * validation belongs on the server at the edge that accepts it (AGENTS.md rule
 * 22), in the task that ships the first write path, where a rejection has a
 * request to be reported against. A function that both folded and validated
 * would have to throw, and every lookup would then need to handle a throw for
 * input that simply does not match any account.
 *
 * ## Never log the result
 *
 * The argument and the return value are an email address, which decision 0017
 * classifies `encrypted + searchable` and which is only plain until Phase 3.
 * Treat both as encrypted data: never log them, never put either in an exception
 * message, a URL, a cache key, a queue payload or a committed test fixture
 * (AGENTS.md rule 11). Identify an account by `id`.
 */
final class EmailAddress
{
    /**
     * The address as it is stored and as it is looked up.
     *
     * Idempotent: normalising an already normalised address returns it
     * unchanged, which is what lets the Phase 3 backfill hash stored values and
     * the login path hash typed ones and get the same answer.
     */
    public static function normalise(#[SensitiveParameter] string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }
}

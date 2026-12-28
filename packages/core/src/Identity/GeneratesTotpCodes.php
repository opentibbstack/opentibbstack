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
 * The time-based code generator, as the sign-in path sees it (Phase 2
 * deliverable 5, decision 0020, task T12).
 *
 * One seam, for one reason: {@see VerifyTotp} promises that every outcome of an
 * attempt — no factor enrolled, an unconfirmed factor, a wrong code, a replayed
 * code, a correct code — costs the **same number of code computations**, and a
 * test can only read that number if there is something to count. This interface
 * is what a counting decorator stands in front of, exactly as
 * `Illuminate\Contracts\Hashing\Hasher` is what the T9 sign-in test decorates.
 *
 * `codeFor()` is deliberately the primitive rather than a "give me the three
 * codes around now" convenience. A convenience would compute three codes inside
 * one call, and a decorator in front of it would count one operation where three
 * were spent — which is the measurement the promise rests on.
 *
 * It lives here rather than in `OpenTibbStack\Core\Encryption` because decision
 * 0020 puts exactly one class in that namespace, and because the reason this
 * interface exists is a sign-in concern rather than a cryptographic one. The
 * implementation is `OpenTibbStack\Core\Encryption\Totp`.
 *
 * Internal (decision 0014 section 3). An application never names it: the
 * published way in is `OpenTibbStack\Core\Contracts\VerifiesSecondFactor`.
 */
interface GeneratesTotpCodes
{
    /**
     * A fresh shared secret, Base32 (RFC 4648) with no padding.
     *
     * 20 random bytes, which is 160 bits and 32 Base32 characters with nothing
     * left over (decision 0020). The value is a credential: never log it, never
     * put it in an exception message, a cache key or a queue payload
     * (AGENTS.md rule 11).
     */
    public function newSecret(): string;

    /**
     * The RFC 6238 time step a Unix timestamp falls in.
     *
     * A counter, not a time. It is what is stored for replay protection, and
     * comparing two of them with `<` is what makes a code single-use.
     */
    public function step(int $timestamp): int;

    /**
     * The code this secret produces at this step, as exactly six ASCII digits,
     * zero padded.
     *
     * Padded rather than numeric, so that a comparison never short-circuits on
     * length: a code of 012345 is six characters, not five.
     *
     * @param  string  $secret  Base32, no padding. Anything off that alphabet is
     *                          refused rather than decoded to something.
     */
    public function codeFor(#[SensitiveParameter] string $secret, int $step): string;

    /**
     * The `otpauth://` provisioning URI for an authenticator app.
     *
     * The label never carries an email address (decision 0020 section 4):
     * AGENTS.md rule 11 bans personal data in URLs, and this is a URL even when
     * it is only ever shown as text.
     */
    public function provisioningUri(
        #[SensitiveParameter] string $secret,
        string $label,
        string $issuer,
    ): string;
}

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * What one assertion ceremony came to (Phase 2 deliverable 5, decision 0021
 * section 5, task T13).
 *
 * Three outcomes, and only three, because only one distinction is worth carrying
 * back across the library boundary:
 *
 *  - **accepted**, with the counter the authenticator reported;
 *  - **refused**, for a reason deliberately not carried — a malformed body, a
 *    wrong origin, a wrong relying-party hash, a bad signature and a stale
 *    challenge are one answer to the person and one answer here;
 *  - **the counter regressed**, which is the one refusal the platform records.
 *    The library checks the counter *after* the signature, so this outcome means
 *    somebody produced a valid signature over a live challenge with the
 *    credential's own private key and the counter still went backwards. That is
 *    worth an audit entry; a wrong signature is not.
 *
 * It exists so that {@see PasskeyCeremonies} can answer in OTS's own vocabulary
 * rather than by letting a `Webauthn\` exception type escape to its caller
 * (decision 0021 section 2). Internal (decision 0014 section 3): nothing outside
 * core sees it, because `OpenTibbStack\Core\Contracts\VerifiesPasskeys` answers
 * a bool.
 */
final readonly class PasskeyAssertionOutcome
{
    private function __construct(
        public bool $accepted,
        public bool $counterRegressed,
        public int $signCount,
    ) {}

    public static function accepted(int $signCount): self
    {
        return new self(accepted: true, counterRegressed: false, signCount: $signCount);
    }

    public static function refused(): self
    {
        return new self(accepted: false, counterRegressed: false, signCount: 0);
    }

    public static function counterRegressed(): self
    {
        return new self(accepted: false, counterRegressed: true, signCount: 0);
    }
}

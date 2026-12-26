<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes;

/**
 * What the "second step complete" page is told (Phase 2 deliverable 5, decision
 * 0023, task T14).
 *
 * Four controllers render `auth/second-factor-done.blade.php` — the sign-in
 * controller for the page of its own, the authenticator controller twice in
 * place, and the recovery controller after an accepted code — and all four have
 * to tell it the same four things. A fourth copy of these lines is a fourth thing
 * to keep in step, and the one that drifted would be a page offering a control
 * the server then refuses.
 *
 * Every value comes from core, over the published contracts, and is a **server**
 * answer: nothing here decides anything, and nothing a page does with these is
 * access control (AGENTS.md rule 16). `SignInSession::complete()` refuses with no
 * unused code whatever the page shows, and `RecoveryCodes::createCodes()`
 * re-checks the replacement rule under a lock.
 */
trait SecondFactorPage
{
    /**
     * The four facts `auth/second-factor-done.blade.php` renders.
     *
     * @return array{passkey: bool, remaining: int|null, replace: bool, totpEnrolment: bool}
     */
    private function donePage(ChoosesSecondFactor $landing, VerifiesRecoveryCodes $codes): array
    {
        // Null unless this session has passed a factor and still matches the
        // account's credential version, which is what makes the three facts below
        // safe to show at all: none of them is told to somebody holding only a
        // password, and none of them is told to a session an operator has just
        // reset.
        $remaining = $landing->recoveryCodesRemaining();

        return [
            'passkey' => $landing->offersPasskeyEnrolment(),
            // Zero means Continue will refuse, and the page offers the
            // create-codes POST instead. One to three is the count the page
            // names; above that it is noise (decision 0023 section 4).
            'remaining' => $remaining,
            // Replacing a set that still has unused codes needs a pass by an
            // authenticator app or a passkey (decision 0023 section 5). Without
            // this control there would be no way to reach a replacement at all.
            'replace' => $remaining !== null && $remaining > 0 && $codes->mayReplace(),
            // A passkey-only account on an installation with passkeys switched
            // off reaches this page through a recovery code, and an authenticator
            // app is the only factor it can add here.
            'totpEnrolment' => $remaining !== null && ! $landing->offersTotp(),
        ];
    }
}

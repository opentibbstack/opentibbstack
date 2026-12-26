<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Recovery codes (Phase 2 deliverable 5, decision 0023, task T14).
 *
 * Deliberately thin, in the shape `SignInController` and `TotpController` set.
 * Everything that decides anything — what a code is, how much an attempt costs,
 * what makes one single use, who may create a set, what is audited, what the
 * session is left holding — is behind
 * `OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes`, in core, on the server.
 * This class renders two pages and coerces one field.
 *
 * It names the contract and not the implementation, because an app layer may
 * depend on `CorePublic` and never on `CoreInternal` (decision 0014 section 4).
 * That is also why a refusal carries no reason here to render: see the contract.
 *
 * ## The three routes declare `ots.central:pending`
 *
 * Not `ots.central:guest`, which would serve them to every stranger who can reach
 * the host, and not the bare `ots.central`, which asks for an identity that does
 * not exist yet at the moment a code is typed. They carry **no** `ots.passkeys`:
 * a recovery code needs no ceremony and no secure context, which is most of the
 * point of having one.
 *
 * ## The codes are shown in one response and never again
 *
 * `storeCodes()` is a POST and there is no GET beside it (decision 0023 section
 * 3). A GET that minted credentials could be triggered from an `<img>` tag, and a
 * GET that reissued them on reload would hand a fresh set to a back button. The
 * response carries `Cache-Control: no-store`, as every response carrying the TOTP
 * secret does, so a shared browser, a proxy or a back-button restore cannot
 * produce credentials that were shown once. Somebody who closes that page creates
 * a new set; there is nothing that can show the old one.
 */
final class RecoveryController extends Controller
{
    use SecondFactorPage;

    /**
     * The one sentence every refused code answers with.
     *
     * One sentence for seven causes — no codes at all, an unknown selector, a
     * wrong verifier, a code already spent, a value that is not a code, an
     * account with no confirmed second factor, and a session opened before the
     * account's credentials changed — because a different sentence per cause tells
     * somebody holding a stolen session which of those they are up against.
     */
    public const string REFUSAL = 'That recovery code is not correct. Check the code and try again.';

    /**
     * The status every refusal answers with: 422, for the reason
     * `SignInController::REFUSAL_STATUS` gives.
     */
    public const int REFUSAL_STATUS = SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * The header the response carrying the codes sends.
     */
    public const string NO_STORE = 'no-store';

    /**
     * The code screen.
     */
    public function show(VerifiesRecoveryCodes $codes, ChoosesSecondFactor $landing): View|RedirectResponse
    {
        if (! $codes->isEnrolled()) {
            // No unused code, so there is nothing to type. Core decides where
            // this person can actually go — never back to a screen that would
            // bounce them here again.
            return $this->elsewhere($landing);
        }

        return view('auth.recovery', [
            'totp' => $landing->offersTotp(),
            'passkey' => $landing->offersPasskey(),
        ]);
    }

    /**
     * One code.
     */
    public function store(
        Request $request,
        VerifiesRecoveryCodes $codes,
        ChoosesSecondFactor $landing,
    ): View|Response {
        if ($codes->verify($this->code($request))) {
            return view('auth.second-factor-done', $this->donePage($landing, $codes));
        }

        return response()->view('auth.recovery', [
            'refusal' => self::REFUSAL,
            'totp' => $landing->offersTotp(),
            'passkey' => $landing->offersPasskey(),
        ], self::REFUSAL_STATUS);
    }

    /**
     * Create a set of codes, replacing any this account holds.
     *
     * The one response that ever carries them.
     */
    public function storeCodes(VerifiesRecoveryCodes $codes): Response|RedirectResponse
    {
        $created = $codes->createCodes();

        if ($created === null) {
            // No pass, a stale session, or a replacement this session may not
            // make. One answer for all three, and the second-factor page is the
            // honest one: it is where the controls are, and a session that has
            // stopped being pending is sent to the sign-in screen by the
            // middleware in front of it rather than by a second decision here.
            return redirect()->route('ots.sign-in.second-factor');
        }

        return response()
            ->view('auth.recovery-codes', ['codes' => $created])
            ->header('Cache-Control', self::NO_STORE);
    }

    /**
     * Send the person wherever their account can actually go.
     *
     * The same method `TotpController` and `PasskeyController` carry, and for the
     * same reason: the one thing this screen may not do is bounce back to a
     * screen that will bounce them here again. `DESTINATION_RECOVERY` is in the
     * default arm deliberately — it is this screen, and answering it with a
     * redirect to this screen is exactly the loop.
     */
    private function elsewhere(ChoosesSecondFactor $landing): RedirectResponse
    {
        return match ($landing->destination()) {
            ChoosesSecondFactor::DESTINATION_TOTP => redirect()->route('ots.sign-in.totp'),
            ChoosesSecondFactor::DESTINATION_ENROL_TOTP => redirect()->route('ots.sign-in.totp.enrol'),
            ChoosesSecondFactor::DESTINATION_PASSKEY => redirect()->route('ots.sign-in.passkey'),
            default => redirect()->route('ots.sign-in'),
        };
    }

    /**
     * The submitted code as a string, whatever arrived.
     *
     * Coerced, not validated, for the reason `SignInController` gives: `code[]=x`
     * arrives as an array, and a validation error would be a differently shaped
     * answer saying the input was malformed. Core refuses anything that is not 24
     * characters of the code alphabet at the same cost as a wrong code.
     */
    private function code(Request $request): string
    {
        $value = $request->input('code');

        return is_string($value) ? $value : '';
    }
}

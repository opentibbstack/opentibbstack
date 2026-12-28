<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\VerifiesPasskeys;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Passkeys as a second factor (Phase 2 deliverable 5, decision 0021, task T13).
 *
 * Deliberately thin, in the shape `SignInController` and `TotpController` set.
 * Everything that decides anything — which account a ceremony belongs to, whether
 * it may enrol, what is stored, what is audited, what the session is left holding
 * — is behind `OpenTibbStack\Core\Contracts\VerifiesPasskeys`, in core, on the
 * server. This class renders two pages and coerces two request bodies.
 *
 * It names the contract and not the implementation, and never the WebAuthn
 * library: an app layer may depend on `CorePublic` and never on `CoreInternal`
 * (decision 0014 section 4), and exactly one core class may name the library
 * (decision 0021 section 2).
 *
 * ## Why the options are in the page
 *
 * Each GET renders its ceremony options into a `<script type="application/json">`
 * block, which is data rather than executable script. No separate `/options`
 * endpoint: the challenge is then bound to the page the person is looking at, a
 * stale tab cannot mint a fresh one, and a later `script-src 'self'` policy needs
 * no exception for anything here.
 *
 * ## Refusals
 *
 * One sentence, one status, the same bytes, for every cause. The POSTs answer
 * JSON because only JavaScript can submit them; the page renders the sentence
 * into the same `role="alert"` element the authenticator screens use.
 */
final class PasskeyController extends Controller
{
    /**
     * The one sentence every refused ceremony answers with.
     *
     * One sentence for a malformed body, a stale or missing challenge, a
     * challenge issued for the other ceremony, an unknown credential, a bad
     * signature, a credential belonging to somebody else, a label that is not a
     * label and a regressed signature counter — because a different sentence per
     * cause tells somebody holding a stolen session which of those they are up
     * against.
     */
    public const string REFUSAL = 'That passkey was not accepted. Try again.';

    /**
     * The status every refusal answers with: 422, for the reason
     * `SignInController::REFUSAL_STATUS` gives.
     */
    public const int REFUSAL_STATUS = SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * What the page says when the browser itself did not finish the ceremony.
     *
     * A certificate error, a cancelled prompt, a timeout and every other
     * browser-side failure end here. Nothing was sent to the server on that path
     * and the challenge is still unused, so saying a passkey "was not accepted"
     * would name a refusal that never happened. One sentence for every cause, for
     * `self::REFUSAL`'s reason, and it carries no error name and no error message:
     * a browser error string is the one place a ceremony leaks an origin.
     */
    public const string BROWSER_FAILURE = 'Your browser did not finish the passkey step. Check that the address '
        .'bar shows a secure connection, then try again.';

    /**
     * What the button says once a POST was attempted and was not accepted.
     *
     * The server consumes a challenge before it verifies anything, so the options
     * in the page are spent and the next click must reload the page to be issued
     * a fresh one. The label changes because the button no longer does what it
     * did: it starts again rather than retrying a ceremony.
     */
    public const string RETRY = 'Try again';

    /**
     * What the page says when the browser cannot run a ceremony at all.
     *
     * A secure context is required — https, or localhost — and a named host over
     * plain http is not one. Rendered rather than hidden, so somebody on the
     * wrong URL is told why instead of meeting a button that does nothing.
     */
    public const string UNSUPPORTED = 'This browser cannot use passkeys here. Passkeys need a secure (https) '
        .'connection.';

    /**
     * What the page says when a wait is in force (Phase 2 deliverable 14, task
     * T18).
     *
     * **Not the refusal sentence.** Nothing about the ceremony was wrong and the
     * server read none of it, so "that passkey was not accepted" would send
     * somebody to look for a broken key. It is a sentence of this page's own,
     * carried on a data attribute like every other one, because the script may
     * never render a response body.
     *
     * It carries **no number**, unlike the sentence the HTML pages show: this one
     * is written into the page when the page is built and would be wrong by the
     * time anybody read it. The browser's own answer carries the seconds in
     * `Retry-After` for anything that wants them.
     */
    public const string WAIT = 'Too many attempts. Wait a few minutes, then try again.';

    /**
     * Show the registration ceremony.
     */
    public function showEnrolment(VerifiesPasskeys $passkeys, ChoosesSecondFactor $landing): View|RedirectResponse
    {
        $options = $passkeys->enrolmentOptions();

        if ($options === null) {
            // No pending session, this session may not enrol (decision 0021
            // section 6), or the cap is reached. All three send the person to
            // whichever screen their account can actually use, which core
            // decides — never back to a screen that would bounce them here again.
            return $this->elsewhere($landing);
        }

        return view('auth.passkey-enrol', [
            'options' => $options,
            'refusal' => self::REFUSAL,
            'browserFailure' => self::BROWSER_FAILURE,
            'retry' => self::RETRY,
            'unsupported' => self::UNSUPPORTED,
            'wait' => self::WAIT,
        ]);
    }

    /**
     * Finish one registration ceremony.
     */
    public function storeEnrolment(Request $request, VerifiesPasskeys $passkeys): JsonResponse
    {
        return $this->answer($passkeys->confirmEnrolment(
            $this->field($request, 'response'),
            $this->field($request, 'label'),
        ));
    }

    /**
     * Show the assertion ceremony.
     */
    public function show(VerifiesPasskeys $passkeys, ChoosesSecondFactor $landing): View|RedirectResponse
    {
        $options = $passkeys->requestOptions();

        if ($options === null) {
            return $this->elsewhere($landing);
        }

        return view('auth.passkey', [
            'options' => $options,
            'refusal' => self::REFUSAL,
            'browserFailure' => self::BROWSER_FAILURE,
            'retry' => self::RETRY,
            'unsupported' => self::UNSUPPORTED,
            'wait' => self::WAIT,
            'totp' => $landing->offersTotp(),
            'recovery' => $landing->offersRecovery(),
        ]);
    }

    /**
     * Check one assertion.
     */
    public function store(Request $request, VerifiesPasskeys $passkeys): JsonResponse
    {
        return $this->answer($passkeys->verify($this->field($request, 'response')));
    }

    /**
     * The one answer shape both POSTs give.
     *
     * A redirect target travels in the accepted answer so the page knows where to
     * go, and nothing else does: there is no reason, no identity and no
     * credential in either body.
     */
    private function answer(bool $accepted): JsonResponse
    {
        if (! $accepted) {
            return response()->json(['ok' => false, 'message' => self::REFUSAL], self::REFUSAL_STATUS);
        }

        return response()->json([
            'ok' => true,
            'redirect' => route('ots.sign-in.second-factor', absolute: false),
        ]);
    }

    /**
     * Send the person wherever their account can actually go.
     *
     * The same method `TotpController` carries, and for the same reason: the one
     * thing neither screen may do is bounce back to a screen that will bounce
     * them here again.
     */
    private function elsewhere(ChoosesSecondFactor $landing): RedirectResponse
    {
        return match ($landing->destination()) {
            ChoosesSecondFactor::DESTINATION_TOTP => redirect()->route('ots.sign-in.totp'),
            ChoosesSecondFactor::DESTINATION_ENROL_TOTP => redirect()->route('ots.sign-in.totp.enrol'),
            // Reached from the enrolment screen when the account is at the
            // ten-passkey cap: the right place is the screen that uses one. It
            // cannot loop from `show()`, because that calls this only when
            // `requestOptions()` was null, which means the account holds no
            // passkey — and then the destination is not this one.
            ChoosesSecondFactor::DESTINATION_PASSKEY => redirect()->route('ots.sign-in.passkey'),
            // Task T14: the dead end with a door, for an account holding an
            // unused recovery code. Reachable from here when passkeys were
            // switched off between the page and the POST.
            ChoosesSecondFactor::DESTINATION_RECOVERY => redirect()->route('ots.sign-in.recovery'),
            // The two dead ends, which this screen has no business rendering, and
            // any slug a later version of core adds: the sign-in screen is the one
            // answer that is always safe.
            default => redirect()->route('ots.sign-in'),
        };
    }

    /**
     * One field of the request body as a string, whatever arrived.
     *
     * Coerced, not validated, for the reason `SignInController` gives: an array
     * or a missing key would otherwise be a differently shaped answer that says
     * the input was malformed. Core refuses an oversized body, a body that is not
     * a ceremony response and a label that is not a label, all at the same cost.
     */
    private function field(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }
}

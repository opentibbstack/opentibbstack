<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\ReAuthenticates;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Confirming it is you, before a sensitive action (Phase 2 deliverable 13,
 * decision 0026 section 13, task T17 PR B).
 *
 * Deliberately thin, in the shape `TotpController` and `PasskeyController` set.
 * Everything that decides anything — which account a ceremony belongs to, which
 * credential version it is checked against, what a code costs, what is audited,
 * how long a pass stays good for — is behind
 * `OpenTibbStack\Core\Contracts\ReAuthenticates`, in core, on the server. This
 * class renders one page and coerces two request bodies.
 *
 * It names the contracts and never an implementation, because an app layer may
 * depend on `CorePublic` and never on `CoreInternal` (decision 0014 section 4),
 * and never the WebAuthn library (decision 0021 section 2). That is also why the
 * refusal carries no reason here to render: see the contract.
 *
 * ## The three routes declare the bare `ots.central`
 *
 * A signed-in identity on a central host, which is exactly the state these
 * screens are for. Not `ots.central:pending`, which is the opposite state —
 * a password proved and nothing further.
 *
 * None of them carries `ots.recent`: a prompt that required a recent factor
 * would require itself. And no production route carries that alias in this
 * release, so nothing redirects anybody here yet; the page is reached by its own
 * address, and task T16 is the first consumer.
 *
 * ## Where a confirmation goes
 *
 * `/account`, always. Nothing travels in a URL and nothing is taken from the
 * request — decision 0022's rule for the sign-in redirect and decision 0026
 * section 4's for the session-ended page, kept. **A POST that the gate stopped is
 * never replayed**: the person confirms, lands on `/account` and presses the
 * button again, because keeping a request body across a credential prompt would
 * put whatever was being submitted into the session store for a window the person
 * may abandon.
 *
 * ## No redirect after a refusal
 *
 * Rendered in place, for the reason `SignInController` gives: a redirect would
 * need either a flashed message, which differs per cause the moment somebody adds
 * one, or a query parameter, which is a URL a stranger can read and share.
 */
final class ReAuthenticateController extends Controller
{
    /**
     * The one sentence every refused code answers with.
     *
     * One sentence for every cause — no confirmed authenticator factor, a value
     * that is not six digits, a wrong code, a code already spent, and a session
     * opened before the account's credentials changed — because a different
     * sentence per cause tells somebody holding a stolen session which of those
     * they are up against.
     *
     * It differs from `TotpController::REFUSAL` on purpose. A code is single use
     * and the column is the same one the sign-in spends, so on this screen the
     * already-used case is the common one rather than the rare one, and a sentence
     * that only said "check your authenticator app" would send somebody to retype
     * the code that was just refused.
     */
    public const string REFUSAL = 'That code is not correct, or it has already been used. Wait for the next code '
        .'and try again.';

    /**
     * The one sentence every refused ceremony answers with.
     *
     * One sentence for a malformed body, a stale or missing challenge, a challenge
     * issued to another account, an unknown credential, a bad signature, a
     * credential belonging to somebody else and a regressed signature counter.
     */
    public const string PASSKEY_REFUSAL = 'That passkey was not accepted. Try again.';

    /**
     * The status every refusal answers with: 422, for the reason
     * `SignInController::REFUSAL_STATUS` gives.
     */
    public const int REFUSAL_STATUS = SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * What the page says when the browser itself did not finish the ceremony.
     *
     * `PasskeyController::BROWSER_FAILURE`'s wording and its reason: nothing was
     * sent on that path and the challenge is still unused, so saying a passkey
     * "was not accepted" would name a refusal that never happened, and a browser
     * error string is the one place a ceremony leaks an origin.
     */
    public const string BROWSER_FAILURE = 'Your browser did not finish the passkey step. Check that the address '
        .'bar shows a secure connection, then try again.';

    /**
     * What the button says once a POST was attempted and was not accepted.
     *
     * The server consumes a challenge before it verifies anything, so the options
     * in the page are spent and the next click must reload the page to be issued a
     * fresh one.
     */
    public const string RETRY = 'Try again';

    /**
     * What the page says when the browser cannot run a ceremony at all.
     */
    public const string UNSUPPORTED = 'This browser cannot use passkeys here. Passkeys need a secure (https) '
        .'connection.';

    /**
     * What the page says when a wait is in force (Phase 2 deliverable 14, task
     * T18).
     *
     * `PasskeyController::WAIT`'s sentence and its reasons, repeated here rather
     * than named across the two controllers: each page carries its own sentences
     * on its own data attributes, and the two screens are free to diverge.
     */
    public const string WAIT = 'Too many attempts. Wait a few minutes, then try again.';

    /**
     * The header this page sends.
     *
     * It says which kinds of credential the account holds, which is a fact about
     * somebody's credentials: a shared browser, a proxy or a back-button restore
     * must not keep it.
     */
    public const string NO_STORE = 'no-store, private';

    /**
     * The page.
     *
     * Served to any signed-in person, including somebody who has just confirmed:
     * saying "you have already confirmed" would be a second shape of answer for a
     * case nothing here is a capability for, and a fresh pass is never worse than
     * a stale one.
     */
    public function show(Request $request, ReAuthenticates $factors, ChoosesSecondFactor $landing): Response
    {
        return $this->page($request, $factors, $landing, refusal: null, status: SymfonyResponse::HTTP_OK);
    }

    /**
     * One authenticator code.
     */
    public function store(
        Request $request,
        ReAuthenticates $factors,
        ChoosesSecondFactor $landing,
    ): RedirectResponse|Response {
        if ($factors->verifyCode($this->field($request, 'code'))) {
            return redirect()->route('ots.account', status: SymfonyResponse::HTTP_SEE_OTHER);
        }

        return $this->page($request, $factors, $landing, self::REFUSAL, self::REFUSAL_STATUS);
    }

    /**
     * One assertion.
     *
     * JSON both ways, because only JavaScript can produce an authenticator
     * response. A redirect target travels in the accepted answer so the page knows
     * where to go, and nothing else does: there is no reason, no identity and no
     * credential in either body.
     */
    public function storePasskey(Request $request, ReAuthenticates $factors): JsonResponse
    {
        if (! $factors->verifyPasskey($this->field($request, 'response'))) {
            return response()->json(
                ['ok' => false, 'message' => self::PASSKEY_REFUSAL],
                self::REFUSAL_STATUS,
            );
        }

        return response()->json([
            'ok' => true,
            'redirect' => route('ots.account', absolute: false),
        ]);
    }

    /**
     * The page, with whichever controls this account can actually use.
     *
     * Both facts are server answers and neither is access control (AGENTS.md rule
     * 16): core applies the same rules whatever is rendered. A control that would
     * always refuse is not shown, because a form that cannot work is worse than no
     * form — `TotpController`'s rule for the recovery link.
     *
     * The options are asked for **after** the code question, so that one page load
     * issues at most one challenge whatever else it renders.
     *
     * ## Telling the two dead ends apart
     *
     * When neither control can be offered, decision 0021 keeps two answers apart:
     * **wrong host** is something the person can act on, by opening the canonical
     * host, and **not available** is not, because the installation has switched
     * passkeys off and only an operator can help. Pointing somebody at a host that
     * cannot help them either is the mistake that distinction exists to prevent.
     *
     * The canonical host comes from core. Whether this request is **on** it is
     * decided by comparing it with `Request::getHost()`, which strips any port and
     * which `Access\CentralRoute` has already established is one of the configured
     * central hosts. That is a choice between two sentences and nothing else: it
     * decides no access, resolves no account and reaches no credential, so
     * AGENTS.md rule 17 is not in play — the ceremony's relying-party ID and
     * origin still come from configuration alone, inside core, which cannot reach
     * a request even by accident (decision 0021 section 3).
     */
    private function page(
        Request $request,
        ReAuthenticates $factors,
        ChoosesSecondFactor $landing,
        ?string $refusal,
        int $status,
    ): Response {
        $totp = $factors->offersTotp();
        $options = $factors->passkeyOptions();

        $canonical = $landing->canonicalHost();

        return response()
            ->view('auth.re-authenticate', [
                'refusal' => $refusal,
                'totp' => $totp,
                'options' => $options,
                // Named only when there is nothing else to offer and this really
                // is a different central host. Null means "there is nothing here
                // and no address that would change that", which is the answer for
                // an installation with passkeys switched off.
                'canonical' => $totp === false && $options === null && $request->getHost() !== $canonical
                    ? $canonical
                    : null,
                'passkeyRefusal' => self::PASSKEY_REFUSAL,
                'browserFailure' => self::BROWSER_FAILURE,
                'retry' => self::RETRY,
                'unsupported' => self::UNSUPPORTED,
                'wait' => self::WAIT,
            ], $status)
            ->header('Cache-Control', self::NO_STORE);
    }

    /**
     * One field of the request body as a string, whatever arrived.
     *
     * Coerced, not validated, for the reason `SignInController` gives: `code[]=x`
     * arrives as an array, and a validation error would be a differently shaped
     * answer that says the input was malformed. Core refuses anything that is not
     * six ASCII digits, and an oversized or unreadable ceremony body, at the same
     * cost as a wrong one.
     */
    private function field(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }
}

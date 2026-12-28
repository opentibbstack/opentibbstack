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
use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The time-based second factor of central sign-in (Phase 2 deliverable 5,
 * decision 0020, task T12).
 *
 * Deliberately thin, in the shape `SignInController` set. Everything that
 * decides anything — which account is being enrolled, what a code costs, what is
 * audited, what the session is left holding, how long a pending state lasts — is
 * behind `OpenTibbStack\Core\Contracts\VerifiesSecondFactor`, in core, on the
 * server. This class renders three pages and coerces the request body.
 *
 * It names the contract and not the implementation, because an app layer may
 * depend on `CorePublic` and never on `CoreInternal` (decision 0014 section 4).
 * That is also why the refusal carries no reason here to render: see the
 * contract.
 *
 * ## The four routes declare `ots.central:pending`
 *
 * Not `ots.central:guest`, which would serve them to every stranger who can
 * reach the host, and not the bare `ots.central`, which asks for an identity
 * that deliberately does not exist yet — nothing calls `Auth::login()` until task
 * T14. `ots.central:pending` is the central host rule admitting a session that
 * holds a verified password and nothing further, which is exactly what these
 * screens are for.
 *
 * ## No redirect after a refusal, and none after success
 *
 * Both answers are rendered in place, for the reason `SignInController` gives: a
 * redirect would need either a flashed message, which differs per cause the
 * moment somebody adds one, or a query parameter, which is a URL a stranger can
 * read and share.
 *
 * The two **cross-screen** redirects are a different thing. A GET on the enrol
 * screen for an account that already holds a confirmed factor goes to the code
 * screen, and a GET on the code screen for an account with nothing confirmed
 * goes to the enrol screen: that is one screen saying "not this one", not a
 * refusal with a reason.
 *
 * ## Nothing that carries the secret may be cached
 *
 * Every response holding the secret or the provisioning URI sends
 * `Cache-Control: no-store` (decision 0020). A shared browser, a proxy or a
 * back-button restore must not be able to produce a credential that was shown
 * once.
 */
final class TotpController extends Controller
{
    use SecondFactorPage;

    /**
     * The one sentence every refused code answers with.
     *
     * One sentence for five causes — no factor enrolled, a factor whose
     * enrolment was never confirmed, a value that is not six digits, a wrong
     * code, and a correct code that has already been used — because a different
     * sentence per cause tells somebody holding a stolen session which of those
     * they are up against.
     */
    public const string REFUSAL = 'That code is not correct. Check your authenticator app and try again.';

    /**
     * The status every refusal answers with: 422, for the reason
     * `SignInController::REFUSAL_STATUS` gives.
     */
    public const int REFUSAL_STATUS = SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * The header every response carrying the secret sends.
     */
    public const string NO_STORE = 'no-store';

    /**
     * The enrolment screen: the secret, once.
     */
    public function showEnrolment(
        VerifiesSecondFactor $factor,
        ChoosesSecondFactor $landing,
    ): Response|RedirectResponse {
        $enrolment = $factor->beginEnrolment();

        if ($enrolment === null) {
            // Three causes and one answer: already confirmed, so re-enrolment
            // would be a credential change; or this session may not enrol at all
            // (decision 0021 section 6), which is what an account already holding
            // a passkey hits.
            //
            // Task T13 sends them to the landing decision and **not** to
            // `ots.sign-in.totp`, which is the redirect loop the enrolment rule
            // would otherwise have introduced: a passkey-only account bounced
            // from the enrol screen to the code screen, where `isEnrolled()` is
            // false, and straight back again.
            return $this->elsewhere($landing);
        }

        return $this->enrolmentPage(
            $enrolment,
            refusal: null,
            status: SymfonyResponse::HTTP_OK,
            passkey: $landing->offersPasskeyEnrolment(),
        );
    }

    /**
     * One enrolment attempt.
     */
    public function storeEnrolment(
        Request $request,
        VerifiesSecondFactor $factor,
        ChoosesSecondFactor $landing,
        VerifiesRecoveryCodes $codes,
    ): Response|RedirectResponse|View {
        if ($factor->confirmEnrolment($this->code($request))) {
            return view('auth.second-factor-done', $this->donePage($landing, $codes));
        }

        $enrolment = $factor->beginEnrolment();

        if ($enrolment === null) {
            // Confirmed between the GET and the POST, confirmed already, or not
            // permitted at all: the refusal above and this are the same answer to
            // the person, which is that this screen has nothing left to do.
            return $this->elsewhere($landing);
        }

        return $this->enrolmentPage(
            $enrolment,
            self::REFUSAL,
            self::REFUSAL_STATUS,
            passkey: $landing->offersPasskeyEnrolment(),
        );
    }

    /**
     * The code screen.
     */
    public function show(VerifiesSecondFactor $factor, ChoosesSecondFactor $landing): View|RedirectResponse
    {
        if (! $factor->isEnrolled()) {
            return redirect()->route('ots.sign-in.totp.enrol');
        }

        return view('auth.totp', [
            'passkey' => $landing->offersPasskey(),
            'recovery' => $landing->offersRecovery(),
        ]);
    }

    /**
     * One code.
     */
    public function store(
        Request $request,
        VerifiesSecondFactor $factor,
        ChoosesSecondFactor $landing,
        VerifiesRecoveryCodes $codes,
    ): View|Response {
        if ($factor->verify($this->code($request))) {
            return view('auth.second-factor-done', $this->donePage($landing, $codes));
        }

        return response()->view('auth.totp', [
            'refusal' => self::REFUSAL,
            'passkey' => $landing->offersPasskey(),
            'recovery' => $landing->offersRecovery(),
        ], self::REFUSAL_STATUS);
    }

    /**
     * Send the person wherever their account can actually go.
     *
     * The landing decision is core's, and the one thing this must never do is
     * bounce back to a screen that will bounce them here again.
     */
    private function elsewhere(ChoosesSecondFactor $landing): RedirectResponse|Response
    {
        return match ($landing->destination()) {
            ChoosesSecondFactor::DESTINATION_TOTP => redirect()->route('ots.sign-in.totp'),
            ChoosesSecondFactor::DESTINATION_PASSKEY => redirect()->route('ots.sign-in.passkey'),
            // Task T14: the dead end with a door, for an account holding an
            // unused recovery code.
            ChoosesSecondFactor::DESTINATION_RECOVERY => redirect()->route('ots.sign-in.recovery'),
            ChoosesSecondFactor::DESTINATION_WRONG_HOST => response()->view('auth.passkey-wrong-host', [
                'canonical' => $landing->canonicalHost(),
                'totp' => $landing->offersTotp(),
                'recovery' => $landing->offersRecovery(),
            ]),
            ChoosesSecondFactor::DESTINATION_UNAVAILABLE => response()->view('auth.second-factor-unavailable'),
            // Including DESTINATION_ENROL_TOTP, which is where this method is
            // called from: answering it with a redirect to the enrol screen is
            // exactly the loop. It cannot happen — core answers that slug only
            // when nothing is enrolled, and then `beginEnrolment()` would not have
            // been null — and if it ever does, the sign-in screen is the one
            // answer that is always safe.
            default => redirect()->route('ots.sign-in'),
        };
    }

    /**
     * The enrolment page, with the secret and the no-store header.
     *
     * The QR image travels with them and is covered by the same header: it is
     * the provisioning URI, so it is the secret (task T12a). It is null when
     * core could not make one, which the template renders as the key and the URI
     * alone.
     *
     * @param  array{secret: string, uri: string, qr: array{size: int, path: string}|null}  $enrolment
     */
    private function enrolmentPage(array $enrolment, ?string $refusal, int $status, bool $passkey = false): Response
    {
        return response()
            ->view('auth.totp-enrol', [
                'passkey' => $passkey,
                'secret' => $enrolment['secret'],
                // Groups of four, which is how a person reads 32 characters off
                // a screen without losing their place. Formatting, done here
                // rather than in core: the value core returns is the value an
                // authenticator app is given.
                'grouped' => implode(' ', str_split($enrolment['secret'], 4)),
                'uri' => $enrolment['uri'],
                'qr' => $enrolment['qr'],
                'refusal' => $refusal,
            ], $status)
            ->header('Cache-Control', self::NO_STORE);
    }

    /**
     * The submitted code as a string, whatever arrived.
     *
     * Coerced, not validated: `code[]=x` arrives as an array, and a validation
     * error would be a differently shaped answer that says the input was
     * malformed. Core refuses anything that is not six ASCII digits at the same
     * cost as a wrong code.
     */
    private function code(Request $request): string
    {
        $value = $request->input('code');

        return is_string($value) ? $value : '';
    }
}

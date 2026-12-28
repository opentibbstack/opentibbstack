<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\CompletesSignIn;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Central sign-in (Phase 2 deliverable 3, decision 0004, task T9).
 *
 * Deliberately thin. Everything that decides anything — which account types may
 * sign in, how long a refusal takes, what is audited, what the session is left
 * holding — is behind `OpenTibbStack\Core\Contracts\VerifiesCredentials`, in
 * core, on the server. This class renders pages, coerces the request body and
 * maps a server-chosen destination to a route of its own.
 *
 * It does not call Laravel's guard anywhere, and may not: decision 0022 section
 * 1 gives that to `OpenTibbStack\Core\Identity\SignInSession` alone, and
 * `tests/Architecture/GuardCallBoundaryTest.php` fails the check command if a
 * second file names it. Task T9 cleared the guard here on a fresh attempt; task
 * T14 moved that behind `signOut()` on the contract, where it is audited.
 *
 * It names the contract and not the implementation, because an app layer may
 * depend on `CorePublic` and never on `CoreInternal` (decision 0014 section 4).
 * That is also why the refusal carries no reason here to render: see the
 * contract.
 *
 * ## The three routes declare `ots.central:guest`
 *
 * Not `ots.public`, which enforces nothing at all — including no host rule — so
 * a sign-in page declared public would also answer on every practice subdomain.
 * `ots.central:guest` is the central host rule with the identity requirement
 * lifted, which is exactly what a sign-in screen is.
 *
 * ## No redirect after a refusal
 *
 * A refusal is rendered in place. A redirect would need either a flashed message
 * (which differs per cause the moment somebody adds one) or a query parameter
 * (which is a URL a stranger can read and share), and the whole point of this
 * screen is that every refusal looks the same.
 *
 * Success **is** a redirect, to the second factor (task T12). Which of the two
 * second-factor screens is resolved on the server and never from input. It does
 * say whether this account has already enrolled — and that is not withheld,
 * because the only person who can see it is somebody who has just produced the
 * account's password, and the enrol and code screens are separate URLs either
 * way. A redirect also means that reloading the second factor is a reload of
 * that screen rather than a repost of a password.
 */
final class SignInController extends Controller
{
    use AccountPage;
    use SecondFactorPage;

    /**
     * The one sentence every refusal answers with.
     *
     * One sentence for five causes — an address no account holds, a wrong
     * password, an account with no password yet, a stored value that is not a
     * hash, and an account type that may not sign in — because a different
     * sentence per cause is how a stranger learns which addresses hold accounts.
     * It names no practice (decision 0015), no account state and no platform.
     */
    public const string REFUSAL = 'Those sign-in details are not correct.';

    /**
     * The status every refusal answers with.
     *
     * 422 rather than 200: the request was well formed and what it asked for was
     * refused, and a crawler or a scripted client should not read a refused
     * sign-in as a successful page.
     */
    public const int REFUSAL_STATUS = SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * What a person is told when their sign-out ended this session but could not
     * end the others (Phase 2 deliverable 13, decision 0026 section 11, task
     * T17).
     *
     * One sentence, and it never says why: the cause is a landlord database that
     * could not be written, which belongs in the operator's log and not in front
     * of somebody who is trying to sign out.
     */
    public const string SIGN_OUT_INCOMPLETE = 'You are signed out here. Other sessions may still be open.';

    /**
     * The session key that sentence survives the redirect under.
     *
     * Flashed by the redirect rather than before it, because signing out throws
     * the session away and starts a new one: anything put there first would go
     * with it.
     */
    public const string SIGN_OUT_INCOMPLETE_KEY = 'ots.sign_out_incomplete';

    /**
     * The sign-in form.
     *
     * Rendered for everybody who reaches it, including somebody who already
     * holds a session: "you are already signed in" is a statement about an
     * account that the person at the keyboard may not be, and sending them
     * somewhere else would be a redirect this screen has no destination for.
     *
     * It carries one sentence when a sign-out ended this session and could not
     * end the others (task T17): the person has to know that a device somewhere
     * may still be holding their account.
     */
    public function show(Request $request): View
    {
        $incomplete = $request->session()->get(self::SIGN_OUT_INCOMPLETE_KEY) === true;

        return view('auth.sign-in', $incomplete ? ['refusal' => self::SIGN_OUT_INCOMPLETE] : []);
    }

    /**
     * The page a browser lands on when the session gate has ended its session
     * (Phase 2 deliverable 13, decision 0026 section 4, task T17).
     *
     * Static. It takes nothing from the request — no cause, no practice and no
     * next step — because the gate redirects here with nothing attached.
     */
    public function sessionEnded(): View
    {
        return view('auth.session-ended');
    }

    /**
     * One attempt.
     *
     * An existing session is thrown away **first**, so that an attempt from a
     * signed-in browser is an ordinary anonymous attempt: it costs the same one
     * hash, it answers the same way, and a wrong password does not leave the
     * previous session standing.
     *
     * Through `signOut()` from task T14, rather than by clearing the guard and
     * the session here: this controller may not call the guard (decision 0022
     * section 1), and the end of a signed-in session is audited like any other.
     * It is guarded by "is anybody signed in" and not called unconditionally,
     * because a sign-out entry on every attempt would be an unauthenticated POST
     * appending to an append-only table — the growth path the refused-attempt
     * decision is about. A previous *pending* session needs nothing here:
     * beginning a new one rotates the session id and forgets the old pass.
     */
    public function store(
        Request $request,
        VerifiesCredentials $credentials,
        ChoosesSecondFactor $landing,
    ): RedirectResponse|Response {
        if ($request->user() !== null) {
            $credentials->signOut();
        }

        // Coerced, not validated: `email[]=x` arrives as an array, and a
        // validation error would be a sixth, differently shaped answer that says
        // the input was malformed. An empty string is refused by the same path as
        // a wrong password, at the same cost.
        $verified = $credentials->verify(
            $this->string($request, 'email'),
            $this->string($request, 'password'),
        );

        if (! $verified) {
            return response()->view(
                'auth.sign-in',
                ['refusal' => self::REFUSAL],
                self::REFUSAL_STATUS,
            );
        }

        // Task T9 rendered a page here saying the second step was not available.
        // Task T12 built one and task T13 built the other, so this sends the
        // person to whichever their account can actually use. Where that is comes
        // from the server, from the pending state `verify()` has just stored, and
        // never from input: see `OpenTibbStack\Core\Identity\SecondFactorLanding`
        // for the table it implements.
        //
        // A redirect rather than a rendered page, so that a reload of the second
        // factor is a reload of that screen and not a repost of a password. The
        // one exception is the dead end below, which has no screen to reload.
        return $this->landing($landing);
    }

    /**
     * The page a passed second factor lands on.
     *
     * A route of its own because a passkey ceremony answers JSON — only
     * JavaScript can submit one — so the page needs somewhere to send the
     * browser. The authenticator screens render the same view in place, for the
     * reason task T12 gives.
     *
     * It is served to any pending session, including one that has not passed a
     * factor: saying "you have not finished" to somebody who reached it by typing
     * the URL would be a second shape of answer for a case the sentence on the
     * page already covers, and nothing on it is a capability.
     */
    public function secondFactor(ChoosesSecondFactor $landing, VerifiesRecoveryCodes $codes): View
    {
        return view('auth.second-factor-done', $this->donePage($landing, $codes));
    }

    /**
     * Finish signing in (Phase 2 deliverable 5, decision 0022, task T14).
     *
     * A POST, because it changes what this browser is: a GET that signed
     * somebody in could be triggered from an `<img>` tag, exactly as a GET
     * sign-out could.
     *
     * It declares `ots.central:pending` like every other second-factor route,
     * and that is what makes the page before it reachable: enrolling a further
     * factor is permitted only from a pending session that has already passed
     * one (decision 0021 section 6), and those screens are `pending` too. Signing
     * somebody in the instant a factor passed would have made "add a passkey"
     * unreachable for the one session allowed to use it.
     *
     * **Core ends a refused attempt, not this method.** Everything `complete()`
     * refuses on — a password taken away, a factor removed, an account type that
     * may not sign in, a session opened before the account's credentials changed
     * — leaves a *pass* in the session, and a pass is what decision 0021 section 6
     * permits enrolling a further factor on. Task T14's PR A ended the session
     * here; decision 0023 section 4 moved it inside `complete()`, because this
     * method cannot tell the refusals apart and must not learn to.
     *
     * There is **one** refusal that leaves the session standing: the account
     * holds no unused recovery code, which is the only one the person can act on.
     * This method tells it from the others by asking core a server-side *fact* —
     * `recoveryCodesRemaining()`, which answers null for a session that has not
     * passed a factor, null for a stale one, and null for one core has just ended
     * — and never by being handed a reason. A reason handed to a caller is a
     * reason a template will eventually render.
     */
    public function continueSignIn(CompletesSignIn $signIn, ChoosesSecondFactor $landing): RedirectResponse
    {
        if ($signIn->complete()) {
            return redirect()->route('ots.account');
        }

        // Core has already ended the session for every refusal but one, so there
        // is no `signOut()` here any more (decision 0023 section 4). What is left
        // to decide is where this person goes, and the one fact that decides it is
        // a server answer rather than a reason core handed over: zero unused
        // recovery codes, for a session that is still pending, has passed a
        // factor and matches the account's credential version. Everything else —
        // including a session core has just ended, which answers null — goes to
        // the sign-in screen, the same answer a stranger gets.
        if ($landing->recoveryCodesRemaining() === 0) {
            return redirect()->route('ots.sign-in.second-factor');
        }

        return redirect()->route('ots.sign-in');
    }

    /**
     * Where a signed-in person lands (task T14), and chooses a practice (tasks
     * T10 PR B and T11).
     *
     * The first route in OTS to declare the bare `ots.central`, which is the
     * enforcement proof as much as the page is: the mode has existed since task
     * T7 and asked for an identity that nothing created until task T14.
     *
     * It lists this account's memberships, one form each, posting a membership
     * id to the first leg of the handoff ({@see HandoffController}). Task T11
     * made this the picker deliverable 4 asks for: each entry is the practice's
     * **name**, with its subdomain as secondary text beside it, for every
     * signed-in person — a decision Max took on 2026-12-27, to be recorded as
     * decision 0025, superseding the "subdomain and never `tenants.name`" half of
     * one bullet in decision 0024 section 8. Decision 0015 is unchanged, and
     * {@see AccountPage} carries why. The list still carries no practice state:
     * choosing a practice that cannot be entered answers the one refusal
     * sentence, like every other cause.
     *
     * What the page is told is {@see AccountPage}'s, because the two refusing
     * legs re-render this same view and a second copy of it is a second thing to
     * keep in step. So is the response, for the `Cache-Control: no-store` the
     * page carries now that the list on it is personal data.
     *
     * No route of its own: `/account` is the picker, and a second URL would be a
     * second place the list is rendered. Still no address and no account type.
     */
    public function account(Request $request): Response
    {
        return $this->accountResponse($request);
    }

    /**
     * Send the person to the screen their account can use, or render the dead
     * end.
     *
     * Every slug the contract publishes today has an arm. The default arm is for
     * a slug a later version of core adds — task T14's recovery codes will add
     * one — and it answers with the sign-in screen rather than guessing: a
     * destination this application does not know is a screen it does not have,
     * and routing somebody to a plausible-looking wrong one is worse than
     * starting them again. The contract says in terms that an unrecognised slug
     * must be refused and never defaulted into another destination.
     */
    private function landing(ChoosesSecondFactor $landing): RedirectResponse|Response
    {
        return match ($landing->destination()) {
            ChoosesSecondFactor::DESTINATION_ENROL_TOTP => redirect()->route('ots.sign-in.totp.enrol'),
            ChoosesSecondFactor::DESTINATION_TOTP => redirect()->route('ots.sign-in.totp'),
            ChoosesSecondFactor::DESTINATION_PASSKEY => redirect()->route('ots.sign-in.passkey'),
            // Task T14. The dead end below has a door now, for an account that
            // holds an unused recovery code; this one is a real screen with a
            // form, so it gets a redirect like the other two.
            ChoosesSecondFactor::DESTINATION_RECOVERY => redirect()->route('ots.sign-in.recovery'),
            // Rendered in place, not redirected: neither is a screen somebody can
            // do anything on, so neither gets a URL of its own.
            ChoosesSecondFactor::DESTINATION_WRONG_HOST => response()->view('auth.passkey-wrong-host', [
                'canonical' => $landing->canonicalHost(),
                'totp' => $landing->offersTotp(),
                'recovery' => $landing->offersRecovery(),
            ]),
            ChoosesSecondFactor::DESTINATION_UNAVAILABLE => response()->view('auth.second-factor-unavailable'),
            default => redirect()->route('ots.sign-in'),
        };
    }

    /**
     * Sign out — of every practice, on every device (Phase 2 deliverable 13,
     * decision 0026 section 11, task T17).
     *
     * POST, never GET: a GET sign-out can be triggered from an `<img>` tag on
     * any page on the internet. It answers the same way whether or not anything
     * was signed in, because whether a session existed is not something to
     * report back.
     *
     * There is one sign-out control and this is it. Somebody with one account,
     * pressing one button, meant the three practices they had open and the laptop
     * they left signed in at home — so this ends every session the account holds
     * rather than only the one in front of them. The button says so, under it, on
     * `/account`.
     *
     * This route is the one the session gate does not answer on
     * (`EnforceSessionLifetime::SIGN_OUT_ROUTE`): somebody whose central session
     * went idle and who presses "Sign out" must still end their practice
     * sessions, and the gate would otherwise have thrown the session away before
     * this method could reach it. CSRF still applies, and core raises the
     * credential version only for a session that is signed in and whose stamp
     * still matches the row.
     */
    public function destroy(VerifiesCredentials $credentials): RedirectResponse
    {
        if ($credentials->signOutEverywhere()) {
            return redirect()->route('ots.sign-in');
        }

        // This session is ended either way. What could not be done is ending the
        // others, and the person has to know that a device somewhere may still be
        // holding their account. The flash is written by the redirect, after the
        // old session has gone.
        return redirect()->route('ots.sign-in')->with(self::SIGN_OUT_INCOMPLETE_KEY, true);
    }

    /**
     * One field of the request body as a string, whatever arrived.
     */
    private function string(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }
}

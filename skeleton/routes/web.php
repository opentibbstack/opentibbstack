<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use App\Http\Controllers\Auth\PasskeyController;
use App\Http\Controllers\Auth\ReAuthenticateController;
use App\Http\Controllers\Auth\RecoveryController;
use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\TotpController;
use App\Http\Controllers\PracticeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| Every route declares exactly one access rule (Phase 2 deliverable 10, task
| T7): ots.public, ots.central, ots.practice or ots.can:<permission>. A route
| that declares
| none is refused before its handler is entered, and
| tests/Architecture/RouteTableDeclarationTest.php fails the check command if one
| is registered.
|
| The alias is written as a string, not through the middleware class constant:
| this file is scanned by tests/Architecture/RoutesConfigCoreInternalTest.php,
| which refuses a reference to a core internal class from routes/ and config/,
| and the middleware classes are internal. Nothing is lost by it — a renamed
| alias does not fail quietly, it fails closed, because an alias that no longer
| matches a declaration leaves the route declaring nothing, which the listener
| refuses and the check command names.
|
| The welcome page is declared ots.public, not left undeclared: "open to
| everyone" is something somebody wrote and a reviewer can see, and a forgotten
| declaration is not.
|
*/

Route::get('/', function () {
    return view('welcome');
})->middleware('ots.public');

/*
| Central sign-in (Phase 2 deliverable 3, task T9).
|
| Declared ots.central:guest, which is the central host rule with the identity
| requirement lifted — a sign-in screen is a central surface that by definition
| has nobody signed in yet. ots.public would not do: it enforces nothing at all,
| including no host rule, so the screen would also answer on every practice
| subdomain, where a cross-practice surface has no business.
|
| The route name ots.sign-in is what the no-identity refusal in ots.central
| redirects to. Renaming it does not fail quietly: the redirect falls back to the
| neutral not-found page, and tests/Architecture/RouteTableDeclarationTest.php
| pins the table.
|
| Sign-out is a POST. A GET sign-out can be triggered from an <img> tag on any
| page on the internet.
*/

Route::middleware('ots.central:guest')->group(function (): void {
    Route::get('/sign-in', [SignInController::class, 'show'])->name('ots.sign-in');
    Route::post('/sign-in', [SignInController::class, 'store'])->name('ots.sign-in.attempt');
    Route::post('/sign-out', [SignInController::class, 'destroy'])->name('ots.sign-out');

    /*
    | Where a browser goes when its session has just been ended (Phase 2
    | deliverable 13, decision 0026 sections 4 and 5, task T17).
    |
    | One static page with one sentence and a link onward. It exists because a
    | sentence cannot be flashed across hosts — the practice host's session is the
    | one being thrown away, and the central host's is a different session on a
    | different cookie — and because neither existing page is right for both
    | cases: /account needs an identity that has just gone, and /sign-in with no
    | explanation leaves somebody wondering what happened to their work.
    |
    | ots.central:guest, so it answers to a browser with no session at all, which
    | is exactly what the browser arriving here has. On a practice host it is the
    | neutral not-found page like every other central path, which is why a
    | practice host redirects to the central origin rather than to a path of its
    | own.
    |
    | Nothing is carried in the URL: no cause, no practice, no next step. The gate
    | sends every cause here with the same 303.
    */
    Route::get('/session-ended', [SignInController::class, 'sessionEnded'])
        ->name('ots.session-ended');
});

/*
| The time-based second factor (Phase 2 deliverable 5, task T12).
|
| Declared ots.central:pending, which is the central host rule admitting a
| session that holds a verified password and nothing further. ots.central:guest
| would serve these to every stranger who can reach the host; the bare
| ots.central asks for an identity that deliberately does not exist yet, because
| nothing calls Auth::login() until task T14.
|
| How long "pending" lasts is not written here: it is enforced once, in core, so
| that task T13's passkey screens inherit it.
|
| The enrol screen is a GET that creates a row the first time it is asked, and
| returns the same secret on a reload until enrolment is confirmed. That is not a
| GET with a side effect on anything a person owns: nothing is usable until a code
| confirms it, and a fresh secret per page view would break an authenticator that
| had already been given one.
*/

Route::middleware('ots.central:pending')->group(function (): void {
    Route::get('/sign-in/totp/enrol', [TotpController::class, 'showEnrolment'])
        ->name('ots.sign-in.totp.enrol');
    Route::post('/sign-in/totp/enrol', [TotpController::class, 'storeEnrolment'])
        ->name('ots.sign-in.totp.enrol.attempt');
    Route::get('/sign-in/totp', [TotpController::class, 'show'])
        ->name('ots.sign-in.totp');
    Route::post('/sign-in/totp', [TotpController::class, 'store'])
        ->name('ots.sign-in.totp.attempt');

    /*
    | Where a passed second factor lands (task T13).
    |
    | A GET and not a rendered POST response, because a passkey ceremony answers
    | JSON — only JavaScript can submit one — so the page has somewhere to send
    | the browser afterwards. It declares ots.central:pending and not
    | ots.passkeys: both factors end here, and the authenticator route renders the
    | same view in place for the reason task T12 gives.
    */
    Route::get('/sign-in/second-factor', [SignInController::class, 'secondFactor'])
        ->name('ots.sign-in.second-factor');

    /*
    | Finishing the sign-in (Phase 2 deliverable 5, decision 0022, task T14).
    |
    | A POST: it changes what this browser is, and a GET that signed somebody in
    | could be triggered from an <img> tag, exactly as a GET sign-out could.
    |
    | ots.central:pending and not ots.central, because the session it acts on is
    | a pending one — it is the request that stops it being pending. That is also
    | what keeps the page before it usable: enrolling a further factor is allowed
    | only from a pending session that has passed one (decision 0021 section 6),
    | and those screens are pending too.
    */
    Route::post('/sign-in/continue', [SignInController::class, 'continueSignIn'])
        ->name('ots.sign-in.continue');

    /*
    | Recovery codes (Phase 2 deliverable 5, decision 0023, task T14).
    |
    | The same ots.central:pending declaration as every other second-factor
    | route, and deliberately **not** inside the ots.passkeys group below: a
    | recovery code needs no ceremony and no secure context, which is most of the
    | point of having one.
    |
    | The creation route is a POST with no GET beside it. A GET that minted
    | credentials could be triggered from an <img> tag, exactly as a GET sign-out
    | could, and a GET that reissued them on reload would hand a fresh set to a
    | back button. Its response is the only one that ever carries the codes, and
    | it sends Cache-Control: no-store.
    */
    Route::get('/sign-in/recovery', [RecoveryController::class, 'show'])
        ->name('ots.sign-in.recovery');
    Route::post('/sign-in/recovery', [RecoveryController::class, 'store'])
        ->name('ots.sign-in.recovery.attempt');
    Route::post('/sign-in/recovery-codes', [RecoveryController::class, 'storeCodes'])
        ->name('ots.sign-in.recovery-codes.create');
});

/*
| Where a signed-in person lands, and the practice picker (Phase 2 deliverables
| 4 and 5, tasks T14, T10 and T11).
|
| The first route to declare the bare ots.central: an identity, and no current
| practice. The mode has existed since task T7 and asked for an identity that
| nothing created until task T14 called the guard.
|
| One page, and the picker is this page: task T11 registers no route of its own,
| because a second URL would be a second place the membership list is rendered.
| Each entry names the practice and its subdomain (decided 2026-12-27, to be
| recorded as decision 0025); the response carries Cache-Control: no-store for
| it, and so do the two handoff refusals, which re-render the same page.
*/

Route::middleware('ots.central')->group(function (): void {
    Route::get('/account', [SignInController::class, 'account'])->name('ots.account');

    /*
    | The two central legs of the handoff (Phase 2 deliverable 3, decision 0024,
    | task T10 PR B).
    |
    | The bare ots.central and not guest: a handoff starts from a signed-in
    | central session, and there is nothing here for a stranger to start.
    |
    | Leg 1 is a POST because it writes — core remembers the chosen practice in
    | the central session, so that leg 3 does not take it from a query — and
    | because a GET that did so could be triggered from an <img> tag.
    |
    | Leg 3 is a GET that mints a credential, which is the one place in OTS that
    | pair appears, and the shape of the flow is what asks for it: leg 2 is a
    | redirect from another host and a redirect cannot be a POST. What makes it
    | safe is the browser handle it carries, which the practice host minted into
    | its own session before the token existed, so a GET somebody else triggers
    | mints nothing they can spend. A reload mints nothing either: core forgets
    | the remembered practice on success and keeps it only on a refusal, so that
    | somebody whose practice was briefly unreachable can press the button again.
    */
    Route::post('/handoff', [HandoffController::class, 'start'])->name('ots.handoff.start');
    Route::get('/handoff/issue', [HandoffController::class, 'issue'])->name('ots.handoff.issue');

    /*
    | Re-authentication for a sensitive action (Phase 2 deliverable 13, decision
    | 0026 section 13, task T17 PR B).
    |
    | The bare ots.central, which is exactly the state these screens are for: a
    | signed-in identity on a central host. Not ots.central:pending, which is a
    | session that has proved a password and nothing further and is the opposite
    | state — the pending services resolve their account through
    | PendingSecondFactor, which answers nothing once somebody is signed in, and
    | none of them was widened to take an identity.
    |
    | None of the three carries ots.recent, which would be a prompt that required
    | itself. **No production route carries it in this release**: the first
    | consumer is task T16 (impersonation), and the middleware is proved by a
    | test-only route in
    | tests/Feature/Identity/ReAuthenticationGateTest.php — the precedent task T10
    | PR A set for shipping ots.practice before any page used it.
    |
    | The GET deliberately does **not** carry ots.passkeys: it serves the code form
    | as well, and must answer the same page whether or not passkeys are switched
    | on, exactly as GET /sign-in/second-factor does. The passkey POST carries it,
    | like the four sign-in passkey routes, so it answers the neutral not-found
    | page when they are off.
    |
    | Both POSTs, because each changes what this browser may do, and a GET that
    | did could be triggered from an <img> tag.
    */
    Route::get('/re-authenticate', [ReAuthenticateController::class, 'show'])
        ->name('ots.re-authenticate');
    Route::post('/re-authenticate', [ReAuthenticateController::class, 'store'])
        ->name('ots.re-authenticate.attempt');
});

Route::middleware(['ots.central', 'ots.passkeys'])->group(function (): void {
    Route::post('/re-authenticate/passkey', [ReAuthenticateController::class, 'storePasskey'])
        ->name('ots.re-authenticate.passkey.attempt');
});

/*
| Inside a practice (Phase 2 deliverable 3, decision 0024 section 5, task T10
| PR B). The first routes in OTS on a practice host.
|
| The two handoff legs declare ots.practice:guest — a current practice, and an
| identity is optional — because the exchange is the request that creates the
| identity on this host. The landing page and sign-out declare the bare
| ots.practice: a current practice, an identity, and a membership of it.
| Deliberately not a permission, because a landing page or a sign-out control
| behind one is a page somebody whose role changed cannot reach, which turns a
| role edit into a lockout.
|
| POST /practice/enter is the one path in OTS exempt from the CSRF check, set in
| bootstrap/app.php and pinned to exactly that path by
| tests/Architecture/CsrfExemptionTest.php. It has to be: the form is served by
| the central host, which cannot read this host's CSRF token and must never be
| able to. What replaces it is the browser handle, which is a random value in
| this host's own session bound to a token that is single use and dead in a
| minute. Sign-out is not exempt and carries an ordinary token, because the page
| that submits it is served by this host.
|
| Sign-out is a POST for the reason the central one is: a GET sign-out can be
| triggered from an <img> tag on any page on the internet.
*/

Route::middleware('ots.practice:guest')->group(function (): void {
    Route::get('/practice/enter', [PracticeController::class, 'arrive'])
        ->name('ots.practice.arrive');
    Route::post('/practice/enter', [PracticeController::class, 'enter'])
        ->name('ots.practice.enter');
});

Route::middleware('ots.practice')->group(function (): void {
    Route::get('/practice', [PracticeController::class, 'show'])->name('ots.practice.home');
    Route::post('/practice/sign-out', [PracticeController::class, 'destroy'])
        ->name('ots.practice.sign-out');
});

/*
| Passkeys as a second factor (Phase 2 deliverable 5, decision 0021, task T13).
|
| The same ots.central:pending declaration as the authenticator routes above,
| plus ots.passkeys, which is not an access declaration: it answers the neutral
| not-found page when `ots.passkeys` is off. The routes are registered either way,
| so the pinned route table is the same in every environment and "the route does
| not exist here" is never a different answer from "the route refuses here".
|
| Each GET embeds its ceremony options in the page as a non-executable JSON data
| block, rather than handing them out from a separate endpoint. That halves the
| route count, removes two CSRF-protected POSTs whose only job is to mint a
| challenge, and binds the challenge to the page the person is looking at: a
| stale tab cannot mint a fresh one without a fresh page load.
|
| Each POST takes JSON, because only JavaScript can produce an authenticator
| response, and answers JSON. A refused ceremony answers one sentence with the
| same bytes whatever the cause.
*/

Route::middleware(['ots.central:pending', 'ots.passkeys'])->group(function (): void {
    Route::get('/sign-in/passkey/enrol', [PasskeyController::class, 'showEnrolment'])
        ->name('ots.sign-in.passkey.enrol');
    Route::post('/sign-in/passkey/enrol', [PasskeyController::class, 'storeEnrolment'])
        ->name('ots.sign-in.passkey.enrol.attempt');
    Route::get('/sign-in/passkey', [PasskeyController::class, 'show'])
        ->name('ots.sign-in.passkey');
    Route::post('/sign-in/passkey', [PasskeyController::class, 'store'])
        ->name('ots.sign-in.passkey.attempt');
});

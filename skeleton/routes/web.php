<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\TotpController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| Every route declares exactly one access rule (Phase 2 deliverable 10, task
| T7): ots.public, ots.central or ots.can:<permission>. A route that declares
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
});

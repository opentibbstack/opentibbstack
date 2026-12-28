<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\RouteDeclarations;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\RequireRecentFactor;
use OpenTibbStack\Core\Identity\SessionEnded;
use OpenTibbStack\Core\Identity\VerifyTotp;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * A route that needs a recent second factor (MASTERPLAN Phase 2 deliverable 13,
 * decision 0026 section 13, task T17 PR B).
 *
 * **No production route carries `ots.recent` in this release.** The first
 * consumer is task T16 (impersonation), so the routes here are probes registered
 * in this file, declared exactly as T16 will declare them. That is the precedent
 * MASTERPLAN set for Phase 1 task T10's state matrix and that Phase 2 task T10
 * PR A used for `ots.practice`, and what it proves is the middleware rather than
 * the pages. `tests/Architecture/MiddlewareOrderTest.php` is what fails the check
 * command the day a production route gains the alias without this file being
 * revisited.
 *
 * They are registered with `web` as well as the declaration, because the gate
 * reads the session and a route registered in a test body gets only the
 * middleware it names — the `web` group is what the real route table gets from
 * `withRouting()`.
 *
 * ## What no test here can see
 *
 * A 419. `PreventRequestForgery::handle()` returns early on `runningUnitTests()`,
 * so the CSRF check never fires under Pest at all. That the prompt answers ahead
 * of it is read from the kernel by `tests/Architecture/MiddlewareOrderTest.php`,
 * the same division `CentralHostSignInTest` has used since task T9.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, StampsSessions::class);

beforeEach(function (): void {
    // The shape task T16 will use: one declaration, plus the gate. A GET and a
    // POST, because the two are answered differently — 303 exists so that a
    // browser follows a stopped POST with a GET.
    Route::middleware(['web', 'ots.central', RequireRecentFactor::ALIAS])->group(function (): void {
        Route::get('/t17b/gated', static fn (): string => 'sensitive');
        Route::post('/t17b/gated', static fn (): string => 'done');
    });
});

it('declares exactly one access rule with the gate on it', function (string $method): void {
    // The property the whole alias rests on: `ots.recent` is not an access
    // declaration, so a route carrying it still declares one rule and the pinned
    // route table does not change.
    $route = collect(Route::getRoutes()->getRoutes())
        ->first(static fn (mixed $route): bool => $route->uri() === 't17b/gated'
            && in_array($method, $route->methods(), true));

    expect($route)->not->toBeNull()
        ->and(RouteDeclarations::declarationsOn($route))->toHaveCount(1)
        ->and(RouteDeclarations::declarationsOn($route)[0]['alias'])->toBe('ots.central')
        ->and(app(RouteDeclarations::class)->refusalFor($route))->toBeNull()
        // And it needs an identity, so a dead session meets the session-ended
        // page here rather than the prompt.
        ->and(RouteDeclarations::admitsWithoutIdentity($route))->toBeFalse();
})->with(['GET', 'POST']);

it('lets a session through while its sign-in pass is still recent', function (): void {
    // Through the real screens from end to end, so what is being read is the pass
    // a real sign-in leaves and not one a fixture invented.
    $this->totpSignedIn();

    $this->get(self::HOST.'/t17b/gated')->assertOk()->assertSee('sensitive');
});

it('dates a sign-in pass from the factor and not from the Continue press', function (): void {
    // Correction to the plan, and the one that matters most about `complete()`:
    // it runs when somebody presses Continue, which may be up to ten minutes
    // after the factor was checked. Stamping the pass with the press would hand a
    // fresh five minutes to a proof that is already stale.
    [$identity, $secret] = $this->totpEnrolled();

    expect($identity->getKey())->toBeInt()
        ->and($secret)->toBeString();

    $this->post(self::HOST.'/sign-in/recovery-codes');

    // Six minutes between the accepted code and the press: inside the ten-minute
    // pending window, so the sign-in still completes, and past the five-minute
    // recency window, so the pass it leaves is already stale.
    $this->travel(6)->minutes();

    $this->post(self::HOST.'/sign-in/continue')->assertRedirect(route('ots.account', [], false));

    $this->get(self::HOST.'/account')->assertOk();

    $this->get(self::HOST.'/t17b/gated')->assertStatus(303)->assertRedirect('/re-authenticate');
});

it('lets a sign-in pass through while the factor itself is still recent', function (): void {
    // The control for the test above: four minutes is inside both windows, so the
    // pass counts. Without this the assertion above could pass because a sign-in
    // records no pass at all.
    $this->totpEnrolled();

    $this->post(self::HOST.'/sign-in/recovery-codes');

    $this->travel(4)->minutes();

    $this->post(self::HOST.'/sign-in/continue')->assertRedirect(route('ots.account', [], false));

    $this->get(self::HOST.'/t17b/gated')->assertOk()->assertSee('sensitive');
});

it('asks a browser to confirm once the pass is stale', function (string $method): void {
    $this->totpSignedIn();

    // Past the window, and well inside both session deadlines, so the only thing
    // that has changed is the age of the pass.
    $this->travel(RecentFactor::WINDOW_SECONDS + 1)->seconds();

    $response = $method === 'GET'
        ? $this->get(self::HOST.'/t17b/gated')
        : $this->post(self::HOST.'/t17b/gated');

    // 303, not 302: the request may be a POST, and 303 tells every browser to
    // follow it with a GET.
    $response->assertStatus(303)
        ->assertRedirect('/re-authenticate')
        ->assertHeader('Cache-Control', 'no-store, private');
})->with(['GET', 'POST']);

it('carries nothing in the redirect it sends', function (): void {
    $this->totpSignedIn();
    $this->travel(RecentFactor::WINDOW_SECONDS + 1)->seconds();

    $location = $this->post(self::HOST.'/t17b/gated')->headers->get('Location');

    // No `?next=`, no action name, no cause and no identity. A redirect target in
    // a URL is a target somebody can tamper with, and a cause in a URL is a cause
    // in a browser history and a referrer header.
    expect($location)->toBe('/re-authenticate');
});

it('answers a request that expects JSON with 403 and one sentence', function (): void {
    $this->totpSignedIn();
    $this->travel(RecentFactor::WINDOW_SECONDS + 1)->seconds();

    // 403 and not SessionEnded's 401: the session is entirely valid and the
    // person is authenticated — what is missing is a recent proof, and 401 would
    // tell a client to discard credentials that are still good.
    $this->postJson(self::HOST.'/t17b/gated')
        ->assertStatus(403)
        ->assertExactJson(['message' => RequireRecentFactor::MESSAGE])
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('never replays a POST that it stopped', function (): void {
    $this->totpSignedIn();
    $this->travel(RecentFactor::WINDOW_SECONDS + 1)->seconds();

    $this->post(self::HOST.'/t17b/gated', ['anything' => 'at all'])->assertStatus(303);

    // The handler never ran, and nothing of the body survives the prompt: the
    // person confirms, lands on /account and presses the button again.
    $this->get(self::HOST.'/re-authenticate')->assertOk()->assertDontSee('at all');
});

it('refuses a session that got in with a recovery code, at once', function (): void {
    // Decision 0026 section 13. A recovery code is a way back into an account
    // whose factor is not to hand; it is not a fresh proof of presence, so such a
    // session has never held a pass and the gate asks for one immediately.
    //
    // Through the real screens, because that is the only thing that can produce
    // this state: a code is spent, the session is marked with the `recovery`
    // method, and `SignInSession::complete()` records no pass for it.
    $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    $this->post(self::HOST.'/sign-out');
    $this->totpSignIn();

    $this->post(self::HOST.'/sign-in/recovery', ['code' => $codes[0]])->assertOk();
    $this->post(self::HOST.'/sign-in/continue')->assertRedirect(route('ots.account', [], false));

    // Signed in, with nine codes left and no pass at all.
    $this->get(self::HOST.'/account')->assertOk();

    $this->get(self::HOST.'/t17b/gated')->assertStatus(303)->assertRedirect('/re-authenticate');
});

it('refuses a session that holds no pass at all', function (): void {
    // Every session signed in before this release, and every session whose keys a
    // client has removed. Fail closed, which is also one re-authentication per
    // session per deployment and nothing worse.
    $identity = $this->totpIdentity('stamped');

    $this->signedInWithStamps($identity);

    $this->get(self::HOST.'/t17b/gated')->assertStatus(303)->assertRedirect('/re-authenticate');
});

it('refuses a pass recorded for another account', function (): void {
    // The identity binding, which is what makes a pass a fact about an account
    // rather than about a browser. Task T16 inherits a refusal from it rather
    // than a hole.
    $identity = $this->totpIdentity('bound');
    $other = $this->totpIdentity('other');

    $this->signedInWithStamps($identity, recentMethod: VerifyTotp::SECOND_FACTOR);

    // The pass is rewritten to name somebody else, leaving everything else as a
    // real sign-in left it.
    $this->withSession([RecentFactor::IDENTITY_KEY => $other->getKey()]);

    $this->get(self::HOST.'/t17b/gated')->assertStatus(303)->assertRedirect('/re-authenticate');
});

it('answers a dead session with the session-ended page and never the prompt', function (): void {
    // The ordering that matters most: asking a session that is already over to
    // prove itself again is the wrong question, and the person would be sent to a
    // page `ots.central` refuses them anyway.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    $this->totpSignedIn();

    $this->travel(6)->minutes();

    $this->get(self::HOST.'/t17b/gated')
        ->assertStatus(303)
        ->assertRedirect(route(SessionEnded::ROUTE, [], absolute: false));
});

it('sends somebody with no identity to the sign-in screen', function (): void {
    // `ots.central` answers first, so a stranger never meets a prompt that would
    // tell them this route exists.
    $this->get(self::HOST.'/t17b/gated')->assertRedirect('/sign-in');
});

it('answers the neutral page on a practice host', function (string $method): void {
    // The host rule is first, always, and before the prompt: a central path on a
    // practice subdomain tells a stranger nothing.
    $response = $method === 'GET'
        ? $this->get('http://demo.ots.test/t17b/gated')
        : $this->post('http://demo.ots.test/t17b/gated');

    $response->assertNotFound();
})->with(['GET', 'POST']);

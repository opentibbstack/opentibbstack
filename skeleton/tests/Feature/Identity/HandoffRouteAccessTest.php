<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Access\PracticeRoute;
use OpenTibbStack\Core\Enums\TenantState;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The fourth access declaration (Phase 2 deliverables 3 and 10, decision 0024
 * section 5, task T10).
 *
 * `ots.practice` is a current practice, and — unless the declaration says
 * `guest` — an identity that **belongs to** that practice. It exists because the
 * handoff exchange runs on a practice host with nobody signed in, and none of
 * the three declarations that came before it can carry such a route: `ots.public`
 * enforces no host rule at all, `ots.central` refuses on a practice host by
 * design, and `ots.can` needs the identity the exchange is about to create.
 *
 * PR A registers no route in `routes/web.php`, so the routes here are probes
 * registered in this file, at the paths PR B will use. That is the precedent
 * MASTERPLAN set for Phase 1 task T10's state matrix, and what it proves is the
 * middleware rather than the pages.
 *
 * ## No test here can see a 419
 *
 * `PreventRequestForgery::handle()` returns early on `runningUnitTests()`, so the
 * CSRF check never fires under the Pest runner at all — with a token, without
 * one, or with a wrong one. What these tests prove is that the **host rule**
 * answers every method with the same bytes, which is the half of the
 * 419-versus-404 oracle a response can show. The other half — that no 419 is
 * reachable on the exchange path in production either, because the path is
 * exempt and the declaration is ordered ahead of the check — is read from the
 * configuration by `tests/Architecture/CsrfExemptionTest.php` and
 * `tests/Architecture/MiddlewareOrderTest.php`. This is the same division
 * `CentralHostSignInTest` has used since task T9.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

beforeEach(function (): void {
    // The paths PR B registers, declared exactly as PR B will declare them.
    Route::middleware(PracticeRoute::ALIAS.':'.PracticeRoute::GUEST_MODE)->group(function (): void {
        Route::get('/practice/enter', static fn (): string => 'arrived');
        Route::post('/practice/enter', static fn (): string => 'exchanged');
    });

    Route::middleware(PracticeRoute::ALIAS)->group(function (): void {
        Route::get('/practice', static fn (): string => 'inside');
        Route::post('/practice/sign-out', static fn (): string => 'left');
    });
});

/**
 * The neutral not-found page, as every refusal in this file answers it.
 */
function t10Neutral(TestResponse $response): void
{
    $response->assertNotFound();
}

it('serves a guest practice route on the practice host', function (string $method, string $path): void {
    $this->handoffPractice('alpha');

    $response = $method === 'GET'
        ? $this->get('http://alpha.ots.test'.$path)
        : $this->post('http://alpha.ots.test'.$path);

    $response->assertOk();
})->with([
    'the arrival leg' => ['GET', '/practice/enter'],
    'the exchange leg' => ['POST', '/practice/enter'],
]);

it('refuses a practice route on the central host', function (string $method, string $path): void {
    // The practice check is first, always, and whatever the mode. A central host
    // holds no tenant, so a practice path there is the neutral page.
    $this->handoffPractice('alpha');

    $response = $method === 'GET'
        ? $this->get('http://ots.test'.$path)
        : $this->post('http://ots.test'.$path);

    t10Neutral($response);
})->with([
    'the arrival leg' => ['GET', '/practice/enter'],
    'the exchange leg' => ['POST', '/practice/enter'],
    'the landing page' => ['GET', '/practice'],
    'sign-out' => ['POST', '/practice/sign-out'],
]);

it('answers a practice route the same way on a practice host and on an unknown host', function (
    string $method,
    string $path,
): void {
    // The oracle test. A stranger must not be able to tell a subdomain that
    // belongs to the platform from one that does not, and the comparison is on
    // the bytes rather than on the status alone.
    $this->handoffPractice('alpha');

    $onPractice = $method === 'GET'
        ? $this->get('http://alpha.ots.test'.$path)
        : $this->post('http://alpha.ots.test'.$path);

    $onUnknown = $method === 'GET'
        ? $this->get('http://nobody.ots.test'.$path)
        : $this->post('http://nobody.ots.test'.$path);

    expect($onPractice->getStatusCode())->toBe($onUnknown->getStatusCode())
        ->and($onPractice->getContent())->toBe($onUnknown->getContent());
})->with([
    'the landing page' => ['GET', '/practice'],
    'sign-out' => ['POST', '/practice/sign-out'],
]);

it('answers the exchange path identically on every host that is not its practice', function (
    string $host,
): void {
    // Including the POST with no token of any kind, which is what a cross-site
    // forgery looks like. There is no 419 to tell apart, because the path is
    // exempt in production and the check does not run under the runner at all.
    $this->handoffPractice('alpha');
    $this->handoffPractice('bravo');

    $refused = $this->post('http://'.$host.'/practice/enter');
    $unknown = $this->post('http://nobody.ots.test/practice/enter');

    expect($refused->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($refused->getContent())->toBe($unknown->getContent());
})->with([
    'the central host' => ['ots.test'],
    'a host nobody configured' => ['elsewhere.test'],
]);

it('refuses a guest practice route on a suspended practice, before the declaration is reached', function (): void {
    // The global host gate answers first, with the 503 notice page decision 0008
    // requires. Nothing about the declaration is reached, which is the point:
    // a state that refuses a request refuses every path on every route.
    $this->handoffPractice('halted', TenantState::Suspended);

    $this->get('http://halted.ots.test/practice/enter')->assertStatus(503);
});

it('refuses a bare practice route to a stranger, and does not redirect', function (string $method, string $path): void {
    // RequirePermission settled this for `ots.can` and the reason is the host
    // rather than a missing route: a redirect here would tell a stranger that
    // this subdomain resolves to a practice. Reaching a practice from a central
    // session is the handoff token, not a redirect.
    $this->handoffPractice('alpha');

    $response = $method === 'GET'
        ? $this->get('http://alpha.ots.test'.$path)
        : $this->post('http://alpha.ots.test'.$path);

    t10Neutral($response);
    $response->assertHeaderMissing('Location');
})->with([
    'the landing page' => ['GET', '/practice'],
    'sign-out' => ['POST', '/practice/sign-out'],
]);

it('refuses a bare practice route to somebody signed in who does not belong here', function (): void {
    // A signed-in identity is a central fact and says nothing about this
    // practice. A membership can be revoked while a session stands, and
    // AuthenticateSession is not in the stack.
    [$identity] = $this->totpSignedIn();

    $mine = $this->handoffPractice('alpha');
    $this->handoffPractice('bravo');

    $membership = $this->handoffMembership($identity, $mine);

    $token = $this->handoffToken($membership, $mine);

    expect($this->handoffEnter($mine, $token)['entered'])->toBeTrue();

    // Signed in, and on the right practice this is fine.
    $this->get('http://alpha.ots.test/practice')->assertOk();

    // The same session on a practice this person does not belong to.
    t10Neutral($this->get('http://bravo.ots.test/practice'));
});

it('refuses a bare practice route once the membership is revoked', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();

    $this->get('http://alpha.ots.test/practice')->assertOk();

    $membership->delete();

    t10Neutral($this->get('http://alpha.ots.test/practice'));
});

it('refuses a route that declares a practice mode nobody offers', function (): void {
    // Fail closed, read as neither of the two. `RouteDeclarations` refuses it
    // and the check command names it; this is the request-path half.
    Route::middleware(PracticeRoute::ALIAS.':nonsense')
        ->get('/practice/probe', static fn (): string => 'probe');

    $this->handoffPractice('alpha');

    t10Neutral($this->get('http://alpha.ots.test/practice/probe'));
});

it('refuses a route that declares a practice rule and a public one', function (): void {
    // Exactly one declaration, never two. A route carrying both reads as locked
    // and would behave as open.
    Route::middleware([PracticeRoute::ALIAS, 'ots.public'])
        ->get('/practice/two', static fn (): string => 'probe');

    $this->handoffPractice('alpha');

    t10Neutral($this->get('http://alpha.ots.test/practice/two'));
});

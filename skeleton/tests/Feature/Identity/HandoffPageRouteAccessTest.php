<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Enums\TenantState;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;
use Tests\TestCase;

/*
 * Every route task T10 PR B registers, on every class of host (Phase 2
 * deliverables 3 and 10, decision 0024 section 5, task T10 PR B).
 *
 * PR A proved the `ots.practice` declaration on probe routes registered inside
 * `HandoffRouteAccessTest`, at the paths this pull request would use. This file
 * is the same matrix against the **real** routes, plus the two central legs,
 * which PR A had nothing to register at all.
 *
 * Six routes and six classes of host: the central host, the practice the person
 * belongs to, another practice, a subdomain nobody has, a suspended practice and
 * one that has left the platform. The answer on the last three comes from the
 * global host gate before any declaration is reached, which is the point — a
 * state that refuses a request refuses every path on every route.
 *
 * ## No test here can see a 419
 *
 * `PreventRequestForgery::handle()` returns early on `runningUnitTests()`, so the
 * CSRF check never fires under the Pest runner, with a token, without one or with
 * a wrong one. What is proved here is that the **host rule** answers every method
 * with the same bytes. That no 419 is reachable in production either — the
 * exchange path is exempt and the declarations are ordered ahead of the check —
 * is read from the configuration by `tests/Architecture/CsrfExemptionTest.php`
 * and `tests/Architecture/MiddlewareOrderTest.php`.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

/**
 * One request, by method, so a dataset can name both.
 */
function t10bRequest(string $method, string $url): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    return $method === 'GET' ? $test->get($url) : $test->post($url);
}

/**
 * Every route this pull request registers.
 *
 * @return list<array{0: string, 1: string}>
 */
function t10bRoutes(): array
{
    return [
        ['POST', '/handoff'],
        ['GET', '/handoff/issue'],
        ['GET', '/practice/enter'],
        ['POST', '/practice/enter'],
        ['GET', '/practice'],
        ['POST', '/practice/sign-out'],
    ];
}

it('answers every new route identically on an unknown host and on a practice that has left', function (): void {
    // The global host gate, before routing and before any session is started.
    // `exited` keeps the neutral 404 rather than getting a page of its own: a
    // practice that has left the platform stops confirming it was ever on it.
    $this->handoffPractice('gone', TenantState::Exited);

    foreach (t10bRoutes() as [$method, $path]) {
        $unknown = t10bRequest($method, 'http://nobody.ots.test'.$path);
        $exited = t10bRequest($method, 'http://gone.ots.test'.$path);

        expect($unknown->getStatusCode())->toBe(404)
            ->and($exited->getStatusCode())->toBe($unknown->getStatusCode())
            ->and($exited->getContent())->toBe($unknown->getContent());
    }
});

it('answers every new route with the notice page on a suspended practice', function (): void {
    // Decision 0008 asks for a notice page, so `suspended` is a 503 with
    // Retry-After and no practice name. It is the one state whose answer
    // confirms that the subdomain resolves to something.
    $this->handoffPractice('halted', TenantState::Suspended);

    foreach (t10bRoutes() as [$method, $path]) {
        t10bRequest($method, 'http://halted.ots.test'.$path)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '3600');
    }
});

it('refuses the two central legs on a practice host, with the neutral page', function (string $method, string $path): void {
    // `ots.central` refuses on a practice host by design, and its practice check
    // runs first: the answer is the neutral page and not a redirect to the
    // sign-in screen, because a redirect would tell a stranger that this
    // subdomain resolves to a practice.
    $this->handoffPractice('alpha');

    $onPractice = t10bRequest($method, 'http://alpha.ots.test'.$path);
    $onUnknown = t10bRequest($method, 'http://nobody.ots.test'.$path);

    expect($onPractice->getStatusCode())->toBe($onUnknown->getStatusCode())
        ->and($onPractice->getContent())->toBe($onUnknown->getContent());

    $onPractice->assertHeaderMissing('Location');
})->with([
    'the start leg' => ['POST', '/handoff'],
    'the issue leg' => ['GET', '/handoff/issue'],
]);

it('refuses the two central legs to a stranger on the central host', function (string $method, string $path): void {
    // The bare `ots.central`: an identity, and no current practice. A handoff
    // starts from a signed-in central session and there is nothing here for a
    // stranger to start, so the answer is the redirect every other `ots.central`
    // route gives on that host.
    t10bRequest($method, 'http://ots.test'.$path)->assertRedirect('/sign-in');
})->with([
    'the start leg' => ['POST', '/handoff'],
    'the issue leg' => ['GET', '/handoff/issue'],
]);

it('refuses every practice route on the central host, with the neutral page', function (string $method, string $path): void {
    // The practice check is first, always, and whatever the mode. A central host
    // holds no tenant, so a practice path there is the neutral page — including
    // for somebody signed in centrally, who learns nothing from it.
    $this->totpSignedIn();
    $this->handoffPractice('alpha');

    $response = t10bRequest($method, 'http://ots.test'.$path);

    $response->assertNotFound()->assertHeaderMissing('Location');
})->with([
    'the arrival leg' => ['GET', '/practice/enter'],
    'the exchange leg' => ['POST', '/practice/enter'],
    'the landing page' => ['GET', '/practice'],
    'sign-out' => ['POST', '/practice/sign-out'],
]);

it('refuses the landing page and sign-out to a stranger on a practice host', function (string $method, string $path): void {
    // RequirePermission settled this and the reason is the host rather than a
    // missing route: a redirect here would tell a stranger that this subdomain
    // resolves to a practice.
    $this->handoffPractice('alpha');

    $onPractice = t10bRequest($method, 'http://alpha.ots.test'.$path);
    $onUnknown = t10bRequest($method, 'http://nobody.ots.test'.$path);

    expect($onPractice->getStatusCode())->toBe($onUnknown->getStatusCode())
        ->and($onPractice->getContent())->toBe($onUnknown->getContent());

    $onPractice->assertHeaderMissing('Location');
})->with([
    'the landing page' => ['GET', '/practice'],
    'sign-out' => ['POST', '/practice/sign-out'],
]);

it('refuses the landing page on a practice the person does not belong to', function (): void {
    // A signed-in identity is a central fact and says nothing about this
    // practice. The bare mode asks for a membership, and the session that
    // entered `alpha` reaches nothing on `bravo`.
    [$identity] = $this->totpSignedIn();

    $mine = $this->handoffPractice('alpha');
    $this->handoffPractice('bravo');

    $membership = $this->handoffMembership($identity, $mine);

    $token = $this->handoffToken($membership, $mine);

    expect($this->handoffEnter($mine, (string) $token)['entered'])->toBeTrue();

    $this->get('http://alpha.ots.test/practice')->assertOk();

    $this->get('http://bravo.ots.test/practice')->assertNotFound();
    $this->post('http://bravo.ots.test/practice/sign-out')->assertNotFound();
});

it('serves the arrival leg on any practice host, because it is a guest route', function (): void {
    // Deliberate, and not a hole: the arrival leg mints a value in the practice
    // host's own session and reaches no database. Entering still needs a token
    // bound to that handle, to that identity and to that practice.
    $this->handoffPractice('alpha');
    $this->handoffPractice('bravo');

    $this->get('http://bravo.ots.test/practice/enter')->assertStatus(303);
});

it('refuses a membership that belongs to somebody else, with the one sentence', function (): void {
    // AGENTS.md rule 17: the server reads the row the body named and refuses
    // unless its identity is the signed-in one. The id is the only thing a
    // client can name, and naming somebody else's answers exactly as naming one
    // that does not exist does.
    [$mine] = $this->totpSignedIn('owner');
    $theirs = $this->totpIdentity('other');

    $tenant = $this->handoffPractice('alpha');

    $notMine = $this->handoffMembership($theirs, $tenant);
    $this->handoffMembership($mine, $tenant);

    $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $notMine->getKey()])
        ->assertStatus(422)
        ->assertSee('That practice is not available.');
});

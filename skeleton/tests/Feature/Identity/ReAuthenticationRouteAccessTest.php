<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\ReAuthenticateController;
use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Identity\RequireRecentFactor;
use Tests\Support\HandoffFixtures;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Who the three confirmation routes answer, and with what (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 13, task T17 PR B).
 *
 * The bare `ots.central`: a signed-in identity, and no current practice. A
 * stranger is sent to the sign-in screen, a practice host gets the neutral
 * not-found page, and the passkey POST gets that same page byte for byte when
 * `ots.passkeys` is off — so "the route refuses here" is never a different answer
 * from "the route does not exist here".
 *
 * `PasskeyRouteAccessTest`'s shape, for the routes that came before these.
 */

uses(
    RollsBackLandlordRows::class,
    TotpFixtures::class,
    RecoveryFixtures::class,
    PasskeyFixtures::class,
    HandoffFixtures::class,
);

/**
 * The bytes a neutral refusal answers with.
 */
function t17bNeutralBody(TestResponse $response): string
{
    $response->assertNotFound();

    return (string) $response->getContent();
}

it('sends a stranger to the sign-in screen', function (string $method, string $path): void {
    $response = $method === 'GET'
        ? $this->get(self::HOST.$path)
        : $this->post(self::HOST.$path);

    $response->assertRedirect('/sign-in');
})->with([
    'the page' => ['GET', '/re-authenticate'],
    'the code POST' => ['POST', '/re-authenticate'],
]);

it('refuses a pending session, which is not a signed-in one', function (string $method, string $path): void {
    // The opposite state from `ots.central:pending`, and deliberately not served
    // here: somebody who has proved a password and nothing further has nothing to
    // re-confirm.
    $this->totpPendingIdentity();

    $response = $method === 'GET'
        ? $this->get(self::HOST.$path)
        : $this->post(self::HOST.$path);

    $response->assertRedirect('/sign-in');
})->with([
    'the page' => ['GET', '/re-authenticate'],
    'the code POST' => ['POST', '/re-authenticate'],
]);

it('answers the neutral page on a practice host, whatever the method', function (
    string $method,
    string $path,
): void {
    // The host rule is first, always: a central path on a practice subdomain
    // tells a stranger nothing, and that is what keeps a practice subdomain
    // indistinguishable from a host the platform has never heard of.
    $this->handoffPractice('alpha');

    $response = $method === 'GET'
        ? $this->get('http://alpha.ots.test'.$path)
        : $this->post('http://alpha.ots.test'.$path);

    expect(t17bNeutralBody($response))->not->toBe('');
})->with([
    'the page' => ['GET', '/re-authenticate'],
    'the code POST' => ['POST', '/re-authenticate'],
    'the passkey POST' => ['POST', '/re-authenticate/passkey'],
]);

it('answers the passkey POST with the neutral page when passkeys are off', function (): void {
    $this->totpSignedIn();

    $body = t17bNeutralBody($this->postJson(self::HOST.'/re-authenticate/passkey', ['response' => '{}']));

    // And the same bytes as the practice-host refusal, asked the same way:
    // `NeutralNotFound` answers JSON to a client that asked for JSON and the HTML
    // page to a browser, so the comparison has to be like for like or it would be
    // comparing two shapes rather than two answers.
    //
    // The practice host is the comparison rather than an unrouted path, because
    // an unrouted path matches no route at all and is answered by Laravel's own
    // page outside the middleware — a different answer that this platform
    // deliberately does not serve for anything it knows about.
    $this->handoffPractice('alpha');

    expect($body)->toBe(t17bNeutralBody(
        $this->postJson('http://alpha.ots.test/re-authenticate/passkey', ['response' => '{}']),
    ));

    // The browser shape as well, which is what somebody who typed the address
    // would meet.
    expect(t17bNeutralBody($this->post(self::HOST.'/re-authenticate/passkey')))
        ->toBe(t17bNeutralBody($this->post('http://alpha.ots.test/re-authenticate/passkey')));
});

it('serves the page on a central host with no practice current', function (): void {
    $this->totpSignedIn();

    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        ->assertSee(RequireRecentFactor::MESSAGE)
        ->assertHeader('Cache-Control', ReAuthenticateController::NO_STORE);
});

it('carries the gate on none of its own routes', function (string $name): void {
    // A prompt that required a recent factor of itself would be a redirect loop.
    $route = app('router')->getRoutes()->getByName($name);

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->not->toContain(RequireRecentFactor::ALIAS)
        ->and($route->gatherMiddleware())->not->toContain(RequireRecentFactor::class);
})->with([
    'ots.re-authenticate',
    'ots.re-authenticate.attempt',
    'ots.re-authenticate.passkey.attempt',
]);

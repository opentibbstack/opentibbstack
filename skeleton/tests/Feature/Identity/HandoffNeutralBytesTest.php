<?php

declare(strict_types=1);

use App\Exceptions\HandoffRefused;
use App\Http\Controllers\Auth\HandoffController;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;

/*
 * An exchange from a browser holding no live handle answers what a stranger gets
 * (Phase 2 deliverable 3, decision 0024 section 6, task T10 PR B).
 *
 * "Every refusal there is `NeutralNotFound::response()`, byte for byte what an
 * unknown host answers — with one exception: a request holding a **live handle**
 * is redirected to the central host it came from, which reveals nothing, because
 * holding a live handle already proves the browser did the arrival leg on this
 * host."
 *
 * The application layer may not name `Tenancy\NeutralNotFound`, which is a core
 * internal (decision 0014 section 4). So the controller throws
 * {@see HandoffRefused} and `bootstrap/app.php` — which is on the reviewed list
 * for exactly that class — renders it through the **same call** the host gate
 * makes. Status and body are therefore identical by construction.
 *
 * ## The one difference, and why it is accepted
 *
 * The headers are not identical, and this file says so rather than hiding it.
 * This refusal happens inside the routed request, **after StartSession**, so the
 * response also carries the session cookie and the XSRF cookie. An unknown host
 * is refused by the global gate before the session starts and carries neither.
 *
 * The cookies are deliberately **not** stripped. Stripping them would be a second
 * code path whose whole job is to keep two answers in step, and the difference
 * tells a stranger only that a session was started on this host — which `GET /`
 * (declared `ots.public`) and `GET /practice/enter` already say out loud on every
 * practice host, each by answering at all. The oracle the neutral page exists to
 * close is "does this subdomain belong to the platform", and that is already
 * answered on those two routes today.
 *
 * `Date` is excluded from the comparison for the obvious reason: two responses
 * made a moment apart can straddle a second.
 */

uses(RollsBackLandlordRows::class, HandoffFixtures::class);

/**
 * Every header of a response, lower cased, minus the ones this comparison
 * excludes on purpose.
 *
 * @return array<string, list<string|null>>
 */
function t10bHeaders(TestResponse $response): array
{
    $headers = $response->headers->all();

    unset($headers['set-cookie'], $headers['date']);

    ksort($headers);

    return $headers;
}

it('answers an exchange with no handle exactly as an unknown host does', function (): void {
    $this->handoffPractice('alpha');

    // No arrival leg was run, so this browser holds no handle at all. A token
    // that was spent, one that expired, one nobody issued and a value that is not
    // a token are one answer, and this is it.
    $refused = $this->post('http://alpha.ots.test/practice/enter', [
        HandoffController::TOKEN_FIELD => str_repeat('ab', 30),
    ]);

    $unknown = $this->post('http://nobody.ots.test/practice/enter', [
        HandoffController::TOKEN_FIELD => str_repeat('ab', 30),
    ]);

    expect($refused->getStatusCode())->toBe(404)
        ->and($refused->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($refused->getContent())->toBe($unknown->getContent())
        ->and(t10bHeaders($refused))->toBe(t10bHeaders($unknown));
});

it('differs from an unknown host only by the session cookies, which is accepted', function (): void {
    // Stated as a test rather than as a comment, so that the day somebody
    // changes it they find out here. The practice-host answer carries cookies
    // because the refusal happens after StartSession; the unknown-host answer is
    // made before any session exists.
    $this->handoffPractice('alpha');

    $refused = $this->post('http://alpha.ots.test/practice/enter');
    $unknown = $this->post('http://nobody.ots.test/practice/enter');

    expect($refused->headers->getCookies())->not->toBe([])
        ->and($unknown->headers->getCookies())->toBe([]);
});

it('sends no Referrer-Policy on the neutral page, where every other leg sends one', function (): void {
    // The four legs send `no-referrer` because they carry a handle or a token.
    // This page carries nothing, and a header the neutral page sent on one host
    // and not on another would be the oracle the page exists to prevent.
    $this->handoffPractice('alpha');

    $refused = $this->post('http://alpha.ots.test/practice/enter');
    $unknown = $this->post('http://nobody.ots.test/practice/enter');

    expect($refused->headers->get('Referrer-Policy'))->toBeNull()
        ->and($unknown->headers->get('Referrer-Policy'))->toBeNull();
});

it('never reports the refusal, because a stranger can cause it', function (): void {
    // The exchange path is an unauthenticated POST exempt from the CSRF check,
    // so anybody on the internet can produce this exception as fast as they can
    // send requests. A reported exception would be a log a stranger can fill.
    expect(app(ExceptionHandler::class)->shouldReport(HandoffRefused::neutrally()))->toBeFalse();
});

it('writes nothing to the log when an exchange is refused', function (): void {
    $this->handoffPractice('alpha');

    Log::spy();

    $this->post('http://alpha.ots.test/practice/enter', [
        HandoffController::TOKEN_FIELD => str_repeat('ab', 30),
    ])->assertNotFound();

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('critical');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('log');
});

it('carries no token, no handle and no id on the exception itself', function (): void {
    // AGENTS.md rules 11 and 12. The message is a constant and there is no
    // previous exception to carry a query, a driver message or a bound value.
    $refusal = HandoffRefused::neutrally();

    expect($refusal->getMessage())->toBe(HandoffRefused::MESSAGE)
        ->and($refusal->getPrevious())->toBeNull()
        ->and($refusal->getMessage())->not->toContain('token')
        ->and($refusal->getMessage())->not->toContain('handle');
});

<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Tests\TestCase;

/*
 * Exactly one path is exempt from the CSRF check (Phase 2 deliverable 3,
 * decision 0024 section 6, task T10).
 *
 * The exemption is real and it is necessary: the handoff exchange is submitted
 * by a form the **central** host served, and the central host cannot read the
 * practice host's CSRF token and must never be able to — the two sessions are
 * host-only (`Tenancy\SessionCookieScope`). What replaces it is the browser
 * handle, which is a random value in the practice host's own session, bound to a
 * token that is single use and dead in a minute. That is what a CSRF token is,
 * plus three properties a CSRF token does not have.
 *
 * ## Why this is a test and not a comment in bootstrap/app.php
 *
 * Because the comment is already there, and a comment does not fail a build. An
 * exempt path is a path where a cross-site POST reaches a handler, so the list
 * has to be a thing a reviewer sees change. One entry is a security argument;
 * two is a second one nobody made.
 *
 * ## It also pins the thing no feature test can see
 *
 * `PreventRequestForgery::handle()` returns early on `runningUnitTests()`, so no
 * Pest test anywhere can observe a 419 — the check does not fire under the
 * runner at all. The property that matters in production, that **no 419 is
 * reachable on the exchange path**, is therefore read from the configuration
 * here rather than from a response, and `MiddlewareOrderTest` reads the ordering
 * that makes the same true for every other practice route.
 */

uses(TestCase::class);

/**
 * The paths the CSRF middleware is configured to skip.
 *
 * Read off the middleware itself rather than off `bootstrap/app.php`, because
 * what matters is what the running application does, and
 * `validateCsrfTokens(except: …)` writes into a static on this class.
 *
 * @return list<string>
 */
function t10CsrfExcept(): array
{
    $property = new ReflectionProperty(PreventRequestForgery::class, 'neverVerify');

    /** @var array<array-key, string> $paths */
    $paths = $property->getValue();

    return array_values($paths);
}

it('exempts exactly one path, and it is the handoff exchange', function (): void {
    // One entry. A second needs a new decision, and a reviewer sees this file
    // change before it arrives.
    expect(t10CsrfExcept())->toBe(['practice/enter']);
});

it('exempts no path that is not a practice path', function (): void {
    // Belt and braces against a wildcard: `*` or `api/*` here would turn the
    // exemption into a hole on every host, including the central one.
    foreach (t10CsrfExcept() as $path) {
        expect($path)->not->toContain('*')
            ->and($path)->toStartWith('practice/');
    }
});

it('does not exempt the central sign-in POSTs', function (): void {
    // Named explicitly, because these are the POSTs whose CSRF protection task
    // T9 went to some trouble to keep, and the except-list is the one place that
    // could take it away without touching the priority list.
    expect(t10CsrfExcept())->not->toContain('sign-in')
        ->and(t10CsrfExcept())->not->toContain('sign-out')
        ->and(t10CsrfExcept())->not->toContain('sign-in/continue');
});

it('cannot fire at all under the test runner, which is why this file reads configuration', function (): void {
    // The probe for the reasoning above: if this ever stops being true, the
    // feature tests gain a 419 they were written not to expect, and this test is
    // where somebody finds out why.
    expect(app()->runningUnitTests())->toBeTrue();
});

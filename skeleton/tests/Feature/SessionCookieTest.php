<?php

declare(strict_types=1);

use OpenTibbStack\Core\Tenancy\SessionCookieScope;
use Symfony\Component\HttpFoundation\Cookie;

/*
 * The session cookie belongs to one host (Phase 2 deliverable 3, task T9).
 *
 * From this task a session cookie carries a verified identity, and tasks T10
 * and T11 add a practice and a handoff to it. A cookie scoped to the domain
 * rather than to the host would be sent to every practice subdomain, which
 * hands a cross-practice session to each practice's own hostname.
 *
 * Two halves: the configuration refuses to boot when the scope is widened, and
 * the cookie a real response sets is host-only in fact and not only in
 * configuration.
 */

it('refuses to boot when the session cookie is scoped to a domain', function (mixed $value): void {
    // An empty string is refused as well as a real domain. It behaves as
    // host-only today, but "unset" and "set to nothing" are different
    // statements and only one of them asks for the default — the rule
    // CentralHosts already sets for the same case.
    expect(static fn () => SessionCookieScope::assertHostOnly($value))
        ->toThrow(RuntimeException::class, SessionCookieScope::ENV_KEY);
})->with([
    'a leading-dot domain' => ['.ots.test'],
    'a bare domain' => ['ots.test'],
    'an empty string' => [''],
    'something that is not a string' => [false],
]);

it('boots when the session cookie is host-only', function (): void {
    SessionCookieScope::assertHostOnly(null);

    // Reached only if nothing was thrown, which is the assertion.
    expect(config(SessionCookieScope::CONFIG_KEY))->toBeNull();
});

it('names the environment variable and the reason, not the code', function (): void {
    expect(static fn () => SessionCookieScope::assertHostOnly('.ots.test'))
        ->toThrow(RuntimeException::class, 'every practice subdomain');
});

it('sets a host-only cookie with the flags the platform expects', function (): void {
    $response = $this->get('http://ots.test/sign-in');

    $response->assertOk();

    $cookies = array_values(array_filter(
        $response->headers->getCookies(),
        static fn (Cookie $cookie): bool => $cookie->getName() === config('session.cookie'),
    ));

    expect($cookies)->toHaveCount(1);

    $cookie = $cookies[0];

    expect($cookie->getDomain())->toBeNull()
        // JavaScript cannot read it.
        ->and($cookie->isHttpOnly())->toBeTrue()
        // Lax, which is what a same-host form POST needs. Task T10's handoff is
        // a cross-host navigation and is the first thing that has to revisit it.
        ->and($cookie->getSameSite())->toBe(Cookie::SAMESITE_LAX);
});

it('has the configuration the cookie above comes from', function (): void {
    // The response above could only be read for the values the configuration
    // already holds, so the configuration is pinned too: a change to any of
    // these is a change somebody has to make on purpose.
    expect(config('session.domain'))->toBeNull()
        ->and(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBe('lax')
        // Hard-coded in config/session.php rather than read from the
        // environment: "php" serialization turns a leaked APP_KEY into a gadget
        // chain.
        ->and(config('session.serialization'))->toBe('json');
});

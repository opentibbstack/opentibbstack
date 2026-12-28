<?php

declare(strict_types=1);

use OpenTibbStack\Core\Tenancy\RedisRequirements;
use OpenTibbStack\Core\Tenancy\SecureCookieScope;

/*
 * The session cookie travels over HTTPS and stays same-site (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 10, task T17).
 *
 * The second half of `Tenancy\SessionCookieScope`, whose docblock hands this rule
 * to deliverable 13 by name. No application and no request: which flags a cookie
 * carries is a fact about configuration.
 */

it('accepts a secure cookie in production', function (): void {
    SecureCookieScope::assertSecure('production', true, 'lax');

    expect(SecureCookieScope::SAME_SITE)->toBe('lax');
});

it('refuses an unset secure flag outside a relaxed environment', function (): void {
    expect(static function (): void {
        SecureCookieScope::assertSecure('production', null, 'lax');
    })->toThrow(RuntimeException::class, 'SESSION_SECURE_COOKIE');

    try {
        SecureCookieScope::assertSecure('production', null, 'lax');
    } catch (RuntimeException $refusal) {
        expect($refusal->getMessage())->toContain('not set')
            ->and($refusal->getMessage())->toContain('[production]');
    }
});

it('refuses false, and the string Laravel would not have cast', function (): void {
    // env() casts only true, false, (true), (false), empty and null, so
    // SESSION_SECURE_COOKIE=1 arrives as the string "1" and would be true by
    // accident. A cookie flag set by a typo is not a flag anybody chose
    // (PasskeyScope's rule).
    foreach ([false, '1', 'true', 0, ''] as $value) {
        expect(static function () use ($value): void {
            SecureCookieScope::assertSecure('production', $value, 'lax');
        })->toThrow(RuntimeException::class, 'must be true');
    }
});

it('lets local and testing serve plain http', function (): void {
    SecureCookieScope::assertSecure('local', null, 'lax');
    SecureCookieScope::assertSecure('testing', false, 'lax');

    expect(SecureCookieScope::RELAXED_ENVIRONMENTS)->toBe(RedisRequirements::RELAXED_ENVIRONMENTS)
        ->and(SecureCookieScope::RELAXED_ENVIRONMENTS)->toBe(['local', 'testing']);
});

it('refuses anything but lax, in every environment', function (): void {
    foreach (['production', 'local', 'testing'] as $environment) {
        foreach (['strict', 'none', null, ''] as $sameSite) {
            expect(static function () use ($environment, $sameSite): void {
                SecureCookieScope::assertSecure($environment, true, $sameSite);
            })->toThrow(RuntimeException::class, 'SESSION_SAME_SITE');
        }
    }
});

it('checks same-site before the environment exemption', function (): void {
    // A development machine must not be able to hold `none`: the handoff's one
    // CSRF-exempt POST is forgeable cross-site under it, and a rule that only
    // applied in production would be a rule nobody meets until deployment day.
    expect(static function (): void {
        SecureCookieScope::assertSecure('local', null, 'none');
    })->toThrow(RuntimeException::class, 'SESSION_SAME_SITE');
});

it('names the configuration keys the session file writes', function (): void {
    expect(SecureCookieScope::SECURE_CONFIG_KEY)->toBe('session.secure')
        ->and(SecureCookieScope::SAME_SITE_CONFIG_KEY)->toBe('session.same_site')
        ->and(SecureCookieScope::SECURE_ENV_KEY)->toBe('SESSION_SECURE_COOKIE')
        ->and(SecureCookieScope::SAME_SITE_ENV_KEY)->toBe('SESSION_SAME_SITE');
});

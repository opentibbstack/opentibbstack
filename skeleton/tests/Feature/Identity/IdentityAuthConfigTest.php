<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Password;
use OpenTibbStack\Core\Models\Landlord\Identity;

/*
 * The authentication provider points at the central identity (Phase 2
 * deliverable 1, decision 0004, task T1).
 *
 * This is configuration rather than behaviour, and it is asserted because the
 * configuration is the only thing standing between "one login for the platform"
 * and a guard that silently resolves nothing. There is still no authentication
 * surface in task T1: no sign-in screen, no route and no guard resolves this
 * provider until deliverable 3 ships the central sign-in. What is proved here is
 * that the wiring names the right class and that the class can carry the
 * contract when that day comes.
 */

it('resolves the default guard through the identity model', function (): void {
    $guard = (string) config('auth.defaults.guard');
    $provider = (string) config("auth.guards.{$guard}.provider");

    expect(config("auth.providers.{$provider}.driver"))->toBe('eloquent')
        ->and(config("auth.providers.{$provider}.model"))->toBe(Identity::class);
});

it('names the identity class rather than reading it from the environment', function (): void {
    // An unset AUTH_MODEL would leave the provider unresolvable and the failure
    // would surface as a broken sign-in rather than as a missing setting. The
    // same fail-closed reasoning as OTS_CENTRAL_DOMAIN, which is also not
    // something a deployment gets to redefine.
    //
    // Asserted against the file with its comments removed, because the claim is
    // about the code and not about the prose. The comment in config/auth.php
    // that explains why the environment variable was dropped has to name it, and
    // a plain text match over the whole file cannot tell an explanation from a
    // call — it would make documenting the decision the thing that fails.
    $source = (string) file_get_contents(config_path('auth.php'));

    $code = implode('', array_map(
        static fn (array|string $token): string => is_array($token) ? $token[1] : $token,
        array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => ! is_array($token)
                || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true),
        ),
    ));

    expect($code)->toContain('Identity::class')
        ->and($code)->not->toContain('AUTH_MODEL');
});

it('is authenticatable', function (): void {
    // The eloquent provider hands back whatever this class is, and every guard
    // in the framework expects the contract. Implementing it now costs nothing
    // and is what makes the configuration above true rather than merely spelled
    // correctly.
    expect(new Identity)->toBeInstanceOf(Authenticatable::class);
});

it('authenticates on the id and the password column', function (): void {
    $identity = new Identity;

    expect($identity->getAuthIdentifierName())->toBe('id')
        ->and($identity->getAuthPasswordName())->toBe('password');
});

it('uses no remember token', function (): void {
    // There is no remember_token column, and an empty name is how Laravel is
    // told so: getRememberToken() returns null and setRememberToken() does
    // nothing, rather than the session guard writing to a column that is not
    // there. Nothing in Phase 2 asks for "remember me" — session security is
    // deliverable 13 — and a long-lived token that survives sign-out is an
    // authentication bypass surface no deliverable needs.
    $identity = new Identity;

    expect($identity->getRememberTokenName())->toBe('')
        ->and($identity->getRememberToken())->toBeNull();

    $identity->setRememberToken('a-token-nothing-asked-for');

    expect($identity->getRememberToken())->toBeNull()
        ->and($identity->getAttributes())->not->toHaveKey('remember_token');
});

it('configures no password broker at all', function (): void {
    // Task T1 recorded this as a gap: config/auth.php had configured a
    // `password_reset_tokens` table since the Phase 0 skeleton and no migration
    // creates it, so the first caller of Password::broker() would have met a
    // missing table rather than an answer. Task T9 closed it by removing the
    // broker rather than by building a reset flow — there is none, and no Phase 2
    // deliverable asks for one.
    //
    // The assertion is now the absence, and the filesystem half stays: a
    // migration that creates the table without a broker to use it would be the
    // same gap from the other end.
    $migrations = glob(database_path('migrations/landlord/*.php')) ?: [];

    $creators = array_values(array_filter(
        $migrations,
        static fn (string $path): bool => str_contains(
            (string) file_get_contents($path),
            'password_reset_tokens',
        ),
    ));

    expect(config('auth.passwords.users'))->toBeNull()
        ->and(config('auth.defaults.passwords'))->toBeNull()
        ->and($creators)->toBe([]);
});

it('cannot resolve a password broker', function (): void {
    // The assertion that matters, rather than the shape of the configuration:
    // nothing can reach a reset flow by asking for one. Deleting the key from
    // config/auth.php would not have achieved this — LoadConfiguration merges
    // the framework's own auth.php and `passwords` is a mergeable option, so a
    // missing key is refilled with the framework's `password_reset_tokens`
    // entry. See the comment in config/auth.php.
    expect(static fn () => Password::broker('users'))
        ->toThrow(InvalidArgumentException::class, 'users');
});

it('still configures the guard the sign-in screen resolves', function (): void {
    // Removing `defaults.passwords` must not take `defaults.guard` with it:
    // Laravel reads the first only when a broker is resolved, and the second on
    // every request.
    expect(config('auth.defaults.guard'))->toBe('web')
        ->and(config('auth.guards.web.driver'))->toBe('session')
        ->and(config('auth.guards.web.provider'))->toBe('users');
});

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Audit\OsUser;

/*
 * The operating-system account behind a cli audit entry (task T-A2).
 *
 * Both platforms are tested on whichever platform this run is happening on,
 * because development runs on Windows and production on Ubuntu: a branch that
 * can only be tested on its own platform is a branch that is tested on neither.
 * The lookups are therefore injected, and these tests supply them.
 */

/**
 * @param  array<string, string>  $environment
 */
function osUser(string $family, array $environment = [], ?string $posixName = null): OsUser
{
    return new OsUser(
        $family,
        static fn (string $variable): ?string => $environment[$variable] ?? null,
        static fn (): ?string => $posixName,
    );
}

it('reads the effective account from the password database on Linux', function (): void {
    // posix_getpwuid(posix_geteuid()), which is the identity the process acts
    // with. This is the one that matters in production.
    $user = osUser('Linux', ['USER' => 'deploy'], posixName: 'practice.admin');

    expect($user->label())->toBe('practice.admin');
});

it('reads the account and the domain from the environment on Windows', function (): void {
    $user = osUser('Windows', ['USERDOMAIN' => 'PRACTICE', 'USERNAME' => 'max']);

    expect($user->label())->toBe('PRACTICE\\max');
});

it('reads the account alone when the Windows machine is not domain-joined', function (): void {
    $user = osUser('Windows', ['USERNAME' => 'max']);

    expect($user->label())->toBe('max');
});

it('falls back to LOGNAME and then USER', function (): void {
    // The POSIX environment variables a login shell sets. Reached when there is
    // no posix extension, or on Windows without USERNAME.
    expect(osUser('Linux', ['LOGNAME' => 'from-logname', 'USER' => 'from-user'])->label())
        ->toBe('from-logname')
        ->and(osUser('Linux', ['USER' => 'from-user'])->label())->toBe('from-user')
        ->and(osUser('Windows', ['USER' => 'from-user'])->label())->toBe('from-user');
});

it('says unknown rather than nothing when no account can be found', function (string $family): void {
    // An entry with an empty actor label would read as an entry nobody wrote.
    expect(osUser($family)->label())->toBe(OsUser::UNKNOWN);
})->with(['Linux', 'Windows', 'Darwin', 'BSD']);

it('prefers the password database over the environment on Linux', function (): void {
    // The environment is writable by the process; the password database is not.
    $user = osUser('Linux', ['LOGNAME' => 'lies', 'USER' => 'lies'], posixName: 'the-truth');

    expect($user->label())->toBe('the-truth');
});

it('caps the label', function (): void {
    // An environment variable is whatever the operator put in it, and a
    // megabyte of it has no business in an audit row.
    $user = osUser('Linux', posixName: str_repeat('a', OsUser::MAX_LENGTH + 50));

    expect($user->label())->toHaveLength(OsUser::MAX_LENGTH);
});

it('never uses get_current_user, which names the script owner and not the operator', function (): void {
    // On a normal deployment every PHP file is owned by the deploy account, so
    // that call would label every command from every operator with one name.
    // The class names the function in its docblock, to say why it is not used,
    // so the comments are stripped before the scan rather than the scan being
    // written around them.
    $code = array_values(array_filter(
        token_get_all((string) file_get_contents(dirname(__DIR__, 2).'/src/Audit/OsUser.php')),
        static fn (array|string $token): bool => is_array($token)
            && ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true),
    ));

    $names = array_map(static fn (array $token): string => (string) $token[1], $code);

    expect($names)->not->toContain('get_current_user');
});

it('wires itself to this machine without throwing', function (): void {
    // The real lookups, whichever platform this is. The value cannot be
    // asserted — it is whoever is running the suite — but it is always a
    // non-empty string.
    expect(OsUser::forThisMachine()->label())->toBeString()->not->toBe('');
});

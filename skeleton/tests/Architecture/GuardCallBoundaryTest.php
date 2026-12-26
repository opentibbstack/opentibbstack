<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PendingSecondFactor;

/*
 * One class may call Laravel's guard (Phase 2 deliverable 5, decision 0022
 * section 1, task T14).
 *
 * Tasks T9, T12 and T13 each wrote, in several files, that nothing calls
 * `Auth::login()` before task T14. That promise was prose. This file is what
 * makes it a check: exactly one OTS class may reach the guard, and a second one
 * fails the check command.
 *
 * ## Why this is a Pest test and not a PHPStan rule
 *
 * Decision 0021 section 2's reasoning, applied to the guard. What has to be
 * enforced is **who may reach a thing**, which is a question about source files;
 * `skeleton/phpstan-disallowed.neon` can ban a named static call, but the guard
 * is reachable four other ways — the `auth()` helper, the `auth` container
 * binding, an injected guard contract, and `->login()` on whatever that
 * injection was called — and `->login()` on an arbitrary receiver is not a
 * static call at all. A ban on the subset PHPStan can see would only say which
 * spelling to use to get around it.
 *
 * It is also not a Deptrac layer: `Illuminate\…` lands in "uncovered" rather
 * than in any layer, so a violation there would never fire.
 *
 * ## Comments are stripped before anything is scanned
 *
 * Eight files explain this boundary and have to name `Auth::login()` to do it.
 * A plain text match cannot tell an explanation from a call, which would make
 * documenting the decision the thing that fails. So each file is reduced to its
 * code with `token_get_all()` first — the technique `IdentityAuthConfigTest`
 * already uses for `config/auth.php` — and every pattern below then means what
 * it says.
 *
 * ## What is scanned, and why those five things
 *
 * There are exactly five ways to reach a guard from OTS code:
 *
 *  1. the `Auth` facade;
 *  2. the `auth()` helper;
 *  3. the `auth` container binding, by any of the spellings that resolve it;
 *  4. a guard contract or the session guard named as a type, which is how an
 *     injected guard arrives;
 *  5. a guard method called on whatever one of those produced.
 *
 * Scan five is the four non-generic method names. `attempt()` and `once()` are
 * deliberately not in it: `VerifyTotp` has a private `attempt()` of its own, and
 * a rule that fired on it would be a rule somebody turns off. Nothing is lost —
 * a guard's `attempt()` can only be reached through one of the first four
 * scans, and those are what catch it.
 *
 * `$request->user()` is not scanned and is not a guard call: it reads the
 * resolver the framework has already filled, cannot sign anybody in or out, and
 * is what `CentralRoute` has refused requests with since task T7.
 *
 * ## The session keys are pinned here too
 *
 * MASTERPLAN's T14 row: the pass "must be read only through
 * PendingSecondFactor, never from the raw session keys". The literal strings are
 * scanned for in the same sweep, because a file that spelled one out would be a
 * file reading a pass without the window and the identity binding decision 0021
 * section 6 put on it.
 */

$repoRoot = dirname(__DIR__, 3);

/**
 * The one class allowed to reach the guard.
 */
const T14_GUARD_FILE = 'packages/core/src/Identity/SignInSession.php';

/**
 * Every PHP file OTS ships, as a path relative to the repository root.
 *
 * The skeleton's app and every package's source. Not `vendor/`, and not
 * `tests/`: a test that could not sign somebody in could not prove that a
 * signed-in person reaches anything.
 *
 * @return list<string>
 */
$t14SourceFiles = static function (string $repoRoot): array {
    $roots = [
        $repoRoot.'/skeleton/app',
        $repoRoot.'/packages/core/src',
        $repoRoot.'/packages/ui/src',
        $repoRoot.'/packages/modules',
    ];

    $files = [];

    foreach ($roots as $root) {
        if (! is_dir($root)) {
            continue;
        }

        /** @var iterable<SplFileInfo> $iterator */
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1));
            }
        }
    }

    sort($files);

    return $files;
};

/**
 * One file's source with every comment and docblock removed.
 */
$t14CodeOf = static function (string $path): string {
    $source = (string) file_get_contents($path);

    return implode('', array_map(
        static fn (array|string $token): string => is_array($token) ? $token[1] : $token,
        array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => ! is_array($token)
                || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true),
        ),
    ));
};

/**
 * The files whose code — not whose comments — matches a pattern.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
$t14Matching = static function (array $files, string $pattern, string $repoRoot) use ($t14CodeOf): array {
    $found = [];

    foreach ($files as $file) {
        if (preg_match($pattern, $t14CodeOf($repoRoot.'/'.$file)) === 1) {
            $found[] = $file;
        }
    }

    return $found;
};

it('finds a source tree to scan', function () use ($t14SourceFiles, $repoRoot): void {
    // Without this every scan below could pass by reading no files at all.
    expect(count($t14SourceFiles($repoRoot)))->toBeGreaterThan(50);
});

it('lets exactly one class name the Auth facade', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    $named = $t14Matching(
        $t14SourceFiles($repoRoot),
        '/Illuminate\\\\Support\\\\Facades\\\\Auth\b/',
        $repoRoot,
    );

    expect($named)->toBe([T14_GUARD_FILE]);
});

it('finds the facade in the one class that is allowed to name it', function () use ($t14Matching, $repoRoot): void {
    // The probe for the scan above: it asserts on a one-item list, so without
    // this it could pass by matching nothing at all.
    expect($t14Matching([T14_GUARD_FILE], '/^\s*use\s+Illuminate\\\\Support\\\\Facades\\\\Auth;/m', $repoRoot))
        ->toBe([T14_GUARD_FILE]);
});

it('calls the guard in the one class that is allowed to', function () use ($t14Matching, $repoRoot): void {
    // The second probe: the allowed file really does call `login()` and
    // `logout()`, so the method scan below is scanning for something that
    // exists.
    expect($t14Matching([T14_GUARD_FILE], '/Auth::login\s*\(/', $repoRoot))->toBe([T14_GUARD_FILE])
        ->and($t14Matching([T14_GUARD_FILE], '/Auth::logout\s*\(/', $repoRoot))->toBe([T14_GUARD_FILE]);
});

it('names no guard contract and no session guard as a type', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // How an injected guard arrives. `Illuminate\Contracts\Auth\Authenticatable`
    // is deliberately not here: it is what the identity model implements, and
    // implementing it reaches no guard.
    $named = $t14Matching(
        $t14SourceFiles($repoRoot),
        '/Illuminate\\\\(?:Contracts\\\\Auth\\\\(?:Guard|StatefulGuard|Factory)|Auth\\\\SessionGuard)\b/',
        $repoRoot,
    );

    expect($named)->toBe([]);
});

it('uses the auth helper nowhere', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    $named = $t14Matching(
        $t14SourceFiles($repoRoot),
        '/(?<![\w$>:\\\\])auth\s*\(/i',
        $repoRoot,
    );

    expect($named)->toBe([]);
});

it('resolves the auth container binding nowhere', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // Every spelling that reaches the same binding: app('auth'), make('auth'),
    // resolve('auth') and $container['auth'].
    $named = $t14Matching(
        $t14SourceFiles($repoRoot),
        '/(?:(?:app|make|resolve)\s*\(\s*|\[\s*)([\'"])auth\1/',
        $repoRoot,
    );

    expect($named)->toBe([]);
});

it('calls no guard method outside the one class', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // The four names a guard has that nothing else in OTS does. See the file
    // docblock for why `attempt()` and `once()` are not among them.
    $named = $t14Matching(
        $t14SourceFiles($repoRoot),
        '/(?:->|::)\s*(?:login|loginUsingId|onceUsingId|setUser)\s*\(/',
        $repoRoot,
    );

    expect($named)->toBe([T14_GUARD_FILE]);
});

it('spells a pending session key in one class only', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // MASTERPLAN's T14 row: the pass is read through PendingSecondFactor and
    // never from a raw key. The prefix covers every key that class declares,
    // including ones a later task adds.
    $named = $t14Matching($t14SourceFiles($repoRoot), '/([\'"])ots\.(?:pending_|second_factor|factor_|passkey_challenge)/', $repoRoot);

    expect($named)->toBe(['packages/core/src/Identity/PendingSecondFactor.php']);
});

it('declares the keys the scan above is looking for', function (): void {
    // The probe for that scan: the prefix really is the one the class uses, so
    // a renamed key cannot make the rule pass by matching nothing.
    expect(PendingSecondFactor::IDENTITY_KEY)->toStartWith('ots.pending_')
        ->and(PendingSecondFactor::SECOND_FACTOR_KEY)->toStartWith('ots.second_factor')
        ->and(PendingSecondFactor::FACTOR_AT_KEY)->toStartWith('ots.factor_')
        ->and(PendingSecondFactor::PASSKEY_CHALLENGE_KEY)->toStartWith('ots.passkey_challenge');
});

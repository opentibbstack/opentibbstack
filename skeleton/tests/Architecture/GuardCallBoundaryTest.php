<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\HandoffSession;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\SessionDeadlines;
use OpenTibbStack\Core\Identity\SessionLifetime;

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
 *
 * Task T10 extends the same sweep to `ots.handoff_*`, pinned to
 * `Identity\HandoffSession`, for the same reason with a sharper edge: one of
 * those keys holds the browser handle a handoff token is bound to, which is a
 * secret with a window on it, and a file that read it from a raw key would be a
 * file reading it without the window (decision 0024 section 3).
 */

$repoRoot = dirname(__DIR__, 3);

/**
 * The one class allowed to reach the guard.
 */
const T14_GUARD_FILE = 'packages/core/src/Identity/SignInSession.php';

/**
 * The one class allowed to spell a handoff session key (task T10).
 *
 * A second file, beside {@see T14_GUARD_FILE}, because the handoff's own keys
 * are a different vocabulary on a different host: `ots.handoff_*` lives on both
 * the central and the practice session and is owned by `Identity\HandoffSession`,
 * while `ots.factor_*` stays with `PendingSecondFactor`, which is what the
 * exchange writes them through.
 */
const T10_HANDOFF_SESSION_FILE = 'packages/core/src/Identity/HandoffSession.php';

/**
 * The one class allowed to spell a session-lifetime key (task T17).
 *
 * A third file, beside the two above, and a third vocabulary: `ots.session_*` is
 * what a **signed-in** session is judged by on every later request, where
 * `ots.factor_*` says which factor opened it and `ots.handoff_*` belongs to one
 * crossing between hosts.
 */
const T17_SESSION_LIFETIME_FILE = 'packages/core/src/Identity/SessionLifetime.php';

/**
 * The one class allowed to spell a recent-factor key (task T17 PR B).
 *
 * A fourth file and a fourth vocabulary: `ots.recent_*` is what a **sensitive
 * action** asks for, where `ots.factor_*` says which factor opened the session,
 * `ots.session_*` says whether the session may still act, and `ots.handoff_*`
 * belongs to one crossing between hosts.
 */
const T17B_RECENT_FACTOR_FILE = 'packages/core/src/Identity/RecentFactor.php';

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

it('spells a handoff session key in one class only', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // Task T10. The same rule as the pass keys above, for the same reason: the
    // browser handle is a secret with a window on it, and a file that read it
    // from a raw key would be a file reading it without the window.
    //
    // The lookahead takes out `ots.handoff_token_ttl`, which is a **configuration
    // key** and not a session key: `Identity\HandoffLifetime` names it, and that
    // class is the one place the lifetime is read. It is excluded by its exact
    // spelling rather than by excluding the file, so a session key added to
    // `HandoffLifetime` would still fail this, and a second configuration key
    // under the same prefix has to be added here — which is a visible change in
    // a file about the boundary.
    $named = $t14Matching($t14SourceFiles($repoRoot), '/([\'"])ots\.handoff_(?!token_ttl)/', $repoRoot);

    expect($named)->toBe([T10_HANDOFF_SESSION_FILE]);
});

it('spells the handoff configuration key in one class only', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // The other half of the lookahead above: the one string it lets through is
    // read in one place, so excluding it from the session-key scan cannot be a
    // way to spell a key somewhere it should not be.
    $named = $t14Matching($t14SourceFiles($repoRoot), '/([\'"])ots\.handoff_token_ttl/', $repoRoot);

    expect($named)->toBe(['packages/core/src/Identity/HandoffLifetime.php']);
});

it('declares the handoff keys the scan above is looking for', function (): void {
    // The probe for that scan.
    expect(HandoffSession::TENANT_KEY)->toStartWith('ots.handoff_')
        ->and(HandoffSession::HANDLE_KEY)->toStartWith('ots.handoff_')
        ->and(HandoffSession::HANDLE_AT_KEY)->toStartWith('ots.handoff_')
        ->and(HandoffSession::CENTRAL_KEY)->toStartWith('ots.handoff_');
});

it('spells a session-lifetime key in one class only', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // Task T17. The same rule as the pass keys and the handoff keys above, for
    // the same reason: the three stamps are what every later request is judged
    // by, and a file that wrote one from somewhere else would be a second place a
    // deadline can be moved.
    //
    // The lookahead takes out the two **configuration** keys under the same
    // prefix, `ots.session_idle_minutes` and `ots.session_absolute_hours`, which
    // `Identity\SessionDeadlines` names and which are not session keys — the
    // technique `ots.handoff_token_ttl` already uses, and for the reason given
    // there: excluding them by their exact spelling means a session key added to
    // `SessionDeadlines` would still fail this.
    $named = $t14Matching(
        $t14SourceFiles($repoRoot),
        '/([\'"])ots\.session_(?!idle_minutes|absolute_hours)/',
        $repoRoot,
    );

    expect($named)->toBe([T17_SESSION_LIFETIME_FILE]);
});

it('spells the session configuration keys in one class only', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // The other half of the lookahead above: the two strings it lets through are
    // read in one place, so excluding them from the session-key scan cannot be a
    // way to spell a key somewhere it should not be.
    $named = $t14Matching(
        $t14SourceFiles($repoRoot),
        '/([\'"])ots\.session_(?:idle_minutes|absolute_hours)/',
        $repoRoot,
    );

    expect($named)->toBe(['packages/core/src/Identity/SessionDeadlines.php']);
});

it('declares the session keys the scan above is looking for', function (): void {
    // The probe for that scan.
    expect(SessionLifetime::STARTED_AT_KEY)->toStartWith('ots.session_')
        ->and(SessionLifetime::SEEN_AT_KEY)->toStartWith('ots.session_')
        ->and(SessionLifetime::VERSION_KEY)->toStartWith('ots.session_')
        // And the probe for the lookahead: the two excluded spellings really are
        // the configuration keys, so the exclusion cannot quietly cover a session
        // key somebody names the same way.
        ->and(SessionDeadlines::IDLE_CONFIG_KEY)->toBe('ots.session_idle_minutes')
        ->and(SessionDeadlines::ABSOLUTE_CONFIG_KEY)->toBe('ots.session_absolute_hours');
});

it('spells a recent-factor key in one class only', function () use ($t14SourceFiles, $t14Matching, $repoRoot): void {
    // Task T17 PR B. A fourth vocabulary, pinned for the same reason as the three
    // above: `ots.recent_*` is what a sensitive action asks for, and a file that
    // wrote one from somewhere else would be a second place a credential prompt
    // can be satisfied. The challenge keys are in the same prefix deliberately —
    // a sign-in challenge lives under `ots.passkey_challenge*` and cannot satisfy a
    // re-authentication, because the two are not in the same place.
    $named = $t14Matching($t14SourceFiles($repoRoot), '/([\'"])ots\.recent_/', $repoRoot);

    expect($named)->toBe([T17B_RECENT_FACTOR_FILE]);
});

it('declares the recent-factor keys the scan above is looking for', function (): void {
    // The probe for that scan: a renamed key cannot make the rule pass by matching
    // nothing at all.
    expect(RecentFactor::AT_KEY)->toStartWith('ots.recent_')
        ->and(RecentFactor::METHOD_KEY)->toStartWith('ots.recent_')
        ->and(RecentFactor::IDENTITY_KEY)->toStartWith('ots.recent_')
        ->and(RecentFactor::CHALLENGE_KEY)->toStartWith('ots.recent_')
        ->and(RecentFactor::CHALLENGE_AT_KEY)->toStartWith('ots.recent_')
        ->and(RecentFactor::CHALLENGE_IDENTITY_KEY)->toStartWith('ots.recent_');
});

it('records a sign-in pass in the one class that is allowed to call the guard', function () use ($t14Matching, $repoRoot): void {
    // Task T17 PR B. A sign-in records the pass a sensitive action asks for, and
    // it does so in this file because this is the file that knows the sign-in
    // happened. The scans above would already fail if the keys were spelt
    // elsewhere; this names the call, so the one-file allow-list is not passing
    // because nothing matched.
    expect($t14Matching([T14_GUARD_FILE], '/recent->record\s*\(/', $repoRoot))->toBe([T14_GUARD_FILE]);
});

it('ends a session in the one class that is allowed to call the guard', function () use ($t14Matching, $repoRoot): void {
    // Task T17 adds two more ways out — a session the platform ends, and every
    // session of an account at once — and both are in the same file. The scans
    // above would already fail if either were anywhere else; this names them, so
    // that the one-file allow-list is not passing because nothing matched.
    expect($t14Matching([T14_GUARD_FILE], '/function endSession\s*\(/', $repoRoot))->toBe([T14_GUARD_FILE])
        ->and($t14Matching([T14_GUARD_FILE], '/function signOutEverywhere\s*\(/', $repoRoot))
        ->toBe([T14_GUARD_FILE]);
});

it('calls the guard in the one class that is allowed to, for the handoff too', function () use ($t14Matching, $repoRoot): void {
    // Task T10 adds a second guard call, and it is in the same file. The scans
    // above would already fail if it were anywhere else; this names it, so that
    // the one-file allow-list is not passing because nothing matched.
    expect($t14Matching([T14_GUARD_FILE], '/completeFromHandoff\s*\(/', $repoRoot))->toBe([T14_GUARD_FILE]);
});

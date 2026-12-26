<?php

declare(strict_types=1);

/*
 * One class may pin the audit actor to an identity (Phase 2 deliverable 5,
 * decision 0022 section 3, task T14).
 *
 * `OpenTibbStack\Core\Audit\ActingIdentity` exists because two entries are
 * written at the one moment the guard disagrees with the truth: the sign-in is
 * committed before `Auth::login()`, and the sign-out is written after the
 * session has gone. Without it both would be `system`, and a person's own
 * sign-in would be the one act missing from "everything this account did".
 *
 * It is also, by construction, a way to decide who an audit entry is about —
 * which decision 0016 says is the framework's job and not a caller's. So its
 * blast radius is pinned here, in the shape `TolerantAuditWriteAllowlistTest`
 * set for the one tolerated audit write: exactly one class may call
 * `whileActingAs()`, and only four files may name the class at all.
 *
 * The method is not called `during()`, which would read better, because
 * `OpenTibbStack\Core\Tenancy\TenantWriteGate` already has a scoped-permission
 * method by that name — and a scan for a call to it would then be a list of
 * exceptions rather than a rule. `TenantMaintenanceAllowlistTest` scans for that
 * call across the repository and does not strip comments, so this file must not
 * spell it out either.
 *
 * The other two guarantees are in the class itself rather than here, because
 * they are type-level: `whileActingAs()` takes an `int` and never an `Actor` or
 * a label, so no caller can put an email address in `actor_label`, and the id it
 * takes is read from the pending session on the server.
 */

$repoRoot = dirname(__DIR__, 3);

/**
 * Every PHP file OTS ships, as a path relative to the repository root.
 *
 * @return list<string>
 */
$t14ActorSourceFiles = static function (string $repoRoot): array {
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
 * The files whose code — not whose comments — matches a pattern.
 *
 * Comments are stripped for the reason `GuardCallBoundaryTest` gives: several
 * files explain this boundary and have to name the class to do it.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
$t14ActorMatching = static function (array $files, string $pattern, string $repoRoot): array {
    $found = [];

    foreach ($files as $file) {
        $code = implode('', array_map(
            static fn (array|string $token): string => is_array($token) ? $token[1] : $token,
            array_filter(
                token_get_all((string) file_get_contents($repoRoot.'/'.$file)),
                static fn (array|string $token): bool => ! is_array($token)
                    || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true),
            ),
        ));

        if (preg_match($pattern, $code) === 1) {
            $found[] = $file;
        }
    }

    return $found;
};

it('finds a source tree to scan', function () use ($t14ActorSourceFiles, $repoRoot): void {
    expect(count($t14ActorSourceFiles($repoRoot)))->toBeGreaterThan(50);
});

it('lets exactly one class pin the audit actor', function () use ($t14ActorSourceFiles, $t14ActorMatching, $repoRoot): void {
    // `whileActingAs()` is the only thing that changes what the resolver
    // answers. The sign-in session is the one class with a reason to: it is the
    // only code in OTS that writes an entry while the guard cannot say who it is
    // about.
    $callers = $t14ActorMatching($t14ActorSourceFiles($repoRoot), '/->\s*whileActingAs\s*\(/', $repoRoot);

    expect($callers)->toBe(['packages/core/src/Identity/SignInSession.php']);
});

it('finds the call in the one class that is allowed to make it', function () use ($t14ActorMatching, $repoRoot): void {
    // The probe for the scan above: it asserts on a one-item list, so without
    // this it could pass by matching nothing at all.
    expect($t14ActorMatching(
        ['packages/core/src/Identity/SignInSession.php'],
        '/acting->whileActingAs\s*\(/',
        $repoRoot,
    ))->toBe(['packages/core/src/Identity/SignInSession.php']);
});

it('names the class in four files and no more', function () use ($t14ActorSourceFiles, $t14ActorMatching, $repoRoot): void {
    // The class itself, the resolver that reads it, the one caller that sets it,
    // and the provider that wires all three. A fifth file is a second place the
    // audit actor can be decided from, which is what this test exists to notice.
    $named = $t14ActorMatching($t14ActorSourceFiles($repoRoot), '/\bActingIdentity\b/', $repoRoot);

    expect($named)->toBe([
        'packages/core/src/Audit/ActingIdentity.php',
        'packages/core/src/Audit/ActorResolver.php',
        'packages/core/src/CoreServiceProvider.php',
        'packages/core/src/Identity/SignInSession.php',
    ]);
});

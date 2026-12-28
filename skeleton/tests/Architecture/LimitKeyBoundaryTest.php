<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\AttemptCounter;

/*
 * One class may spell a rate-limit key (MASTERPLAN Phase 2 deliverable 14,
 * decision 0027, task T18).
 *
 * `GuardCallBoundaryTest`'s rule, applied to the counters. A key assembled
 * somewhere else is a key assembled without the rules that make it safe: no
 * email address, readable or digested, goes in one; a known browser is keyed by
 * its row id and never by the handle in its cookie, because that handle is a
 * secret while its rows are live; and every key goes to the `default` Redis
 * connection, which no tenant switch re-prefixes.
 *
 * ## Comments are stripped before anything is scanned
 *
 * `GuardCallBoundaryTest`'s reason: several files explain this boundary and have
 * to name the prefix to do it, and a plain text match cannot tell an explanation
 * from a key. So each file is reduced to its code with `token_get_all()` first
 * and the pattern below then means what it says.
 */
$repoRoot = dirname(__DIR__, 3);

const T18_COUNTER_FILE = 'packages/core/src/Identity/AttemptCounter.php';

/**
 * Every PHP file in the trees an OTS rule applies to.
 *
 * @return list<string>
 */
$t18SourceFiles = static function (string $repoRoot): array {
    $files = [];

    foreach (['skeleton/app', 'packages/core/src', 'packages/ui/src', 'packages/modules'] as $tree) {
        $root = $repoRoot.'/'.$tree;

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
 * @param  list<string>  $files
 * @return list<string>
 */
$t18Matching = static function (array $files, string $pattern, string $repoRoot): array {
    $found = [];

    foreach ($files as $file) {
        $source = (string) file_get_contents($repoRoot.'/'.$file);

        $code = implode('', array_map(
            static fn (array|string $token): string => is_array($token) ? $token[1] : $token,
            array_filter(
                token_get_all($source),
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

it('finds a source tree to scan', function () use ($t18SourceFiles, $repoRoot): void {
    // Without this every scan below could pass by reading no files at all.
    expect(count($t18SourceFiles($repoRoot)))->toBeGreaterThan(50);
});

it('spells a limit key prefix in one class only', function () use ($t18SourceFiles, $t18Matching, $repoRoot): void {
    $named = $t18Matching($t18SourceFiles($repoRoot), '/([\'"])ots:limit:/', $repoRoot);

    expect($named)->toBe([T18_COUNTER_FILE]);
});

it('declares the prefix the scan above is looking for', function (): void {
    // The probe for that scan: the prefix really is the one the class uses, so a
    // renamed one cannot make the rule pass by matching nothing.
    expect(AttemptCounter::KEY_PREFIX)->toBe('ots:limit:');
});

it('keeps every scope under that prefix', function (): void {
    // A scope is concatenated onto the prefix by `LoginGuard`, so a scope that
    // carried a prefix of its own would be a key the scan above never sees.
    foreach ([
        AttemptCounter::SCOPE_PASSWORD,
        AttemptCounter::SCOPE_PASSWORD_BROWSER,
        AttemptCounter::SCOPE_FACTOR,
        AttemptCounter::SCOPE_ENROLMENT,
        AttemptCounter::SCOPE_CEILING,
    ] as $scope) {
        expect($scope)->not->toContain('ots:')
            ->and($scope)->toEndWith(':');
    }
});

it('lets no other class run a Redis script', function () use ($t18SourceFiles, $t18Matching, $repoRoot): void {
    // The counters are the only thing in OTS that evaluates Lua. A second caller
    // is a second place the atomicity argument has to be made, and the whole
    // point of one EVAL per charge is that the argument is made once.
    $named = $t18Matching($t18SourceFiles($repoRoot), '/([\'"])eval([\'"])|->\s*eval\s*\(/', $repoRoot);

    expect($named)->toBe([T18_COUNTER_FILE]);
});

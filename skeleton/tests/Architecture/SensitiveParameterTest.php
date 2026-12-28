<?php

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use Tests\Support\SensitiveProbe;

// `SensitiveParameter` is deliberately not imported: this file has no namespace,
// and a `use` statement for a non-compound name in the global namespace has no
// effect and makes PHP say so. It is named in full below.

/*
 * A parameter that carries a credential or an address says so (MASTERPLAN Phase
 * 2 deliverable 14, `AGENTS.md` rule 11).
 *
 * ## Why this is a check and not a habit
 *
 * PHP builds an exception's stack trace with the **arguments** of every frame,
 * truncating a string at fifteen characters, unless `zend.exception_ignore_args`
 * is on — and that setting is on by default only in the shipped production
 * `php.ini`, not in PHP itself, not on a developer machine and not in every
 * container image. So with it off, one reported exception from anywhere below
 * `VerifiesCredentials::verify()` writes the typed address and the first fifteen
 * characters of the password into the application log.
 *
 * `#[SensitiveParameter]` replaces such an argument with `Object(SensitiveParameterValue)`
 * in every trace, whatever the setting says. It is therefore the only defence
 * that does not depend on configuration, which is why it is checked here rather
 * than left to whoever writes the next method.
 *
 * It does not replace the other rules. Nothing in OTS logs a credential on
 * purpose, no address reaches an audit column, and
 * `tests/Feature/Identity/SignInTraceTest.php` proves the trace itself.
 *
 * ## What is scanned
 *
 * Every class, interface, trait and enum under `packages/core/src` and
 * `skeleton/app`, by reflection rather than by text: an attribute is a language
 * construct, and a regular expression would pass on `// #[SensitiveParameter]` in
 * a comment and fail on one written across two lines.
 *
 * A parameter is in scope when its name is one of {@see T18_SENSITIVE_NAMES} and
 * its type is `string` or `?string`. An `array` of codes is **not** in scope here
 * — PHP truncates an array argument to `Array` in a trace, so it leaks nothing —
 * and the two that hold plaintext carry the attribute anyway.
 *
 * Closures are scanned separately below, by token, because a closure has no class
 * to reflect from.
 */
$repoRoot = dirname(__DIR__, 3);

/**
 * The parameter names that carry a credential or an address.
 */
const T18_SENSITIVE_NAMES = ['email', 'address', 'password', 'code', 'token', 'verifier', 'secret'];

/**
 * The reviewed exceptions: `Class::method` with `$parameter`, and why.
 *
 * Short on purpose. To add an entry, say what the value really is; if it is a
 * credential or an address, the answer is the attribute rather than a line here.
 *
 * @var array<string, string>
 */
const T18_ALLOWED_WITHOUT = [
    // None today. Every string parameter in the two trees whose name is on the
    // list above really does carry a credential or an address, which is why the
    // list reads the way it does. The array is kept so that the next genuine
    // exception has somewhere to be argued rather than somewhere to be hidden:
    // a reviewer sees it in the diff of a file about the rule.
];

/**
 * Every PHP file in the two scanned trees.
 *
 * @return list<string>
 */
$t18Files = static function (string $repoRoot): array {
    $files = [];

    foreach (['packages/core/src' => 'OpenTibbStack\\Core\\', 'skeleton/app' => 'App\\'] as $tree => $prefix) {
        $root = $repoRoot.'/'.$tree;

        if (! is_dir($root)) {
            continue;
        }

        /** @var iterable<SplFileInfo> $iterator */
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

            $files[] = $prefix.str_replace('/', '\\', substr($relative, 0, -4));
        }
    }

    sort($files);

    return $files;
};

/**
 * Every parameter in scope, as `Class::method($parameter)` mapped to whether it
 * carries the attribute.
 *
 * @param  list<string>  $classes
 * @return array<string, bool>
 */
$t18Walk = static function (array $classes): array {
    $found = [];

    foreach ($classes as $class) {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);

        foreach ($reflection->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
                // Inherited, and already scanned where it is declared — unless it
                // is declared outside the two trees, which is Laravel's own code
                // and not this rule's business.
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                if (! in_array($parameter->getName(), T18_SENSITIVE_NAMES, true)) {
                    continue;
                }

                $type = $parameter->getType();

                if (! $type instanceof ReflectionNamedType || $type->getName() !== 'string') {
                    continue;
                }

                $found[sprintf(
                    '%s::%s($%s)',
                    $reflection->getName(),
                    $method->getName(),
                    $parameter->getName(),
                )] = $parameter->getAttributes(SensitiveParameter::class) !== [];
            }
        }
    }

    ksort($found);

    return $found;
};

/**
 * Every parameter in scope, marked or not.
 *
 * @param  list<string>  $classes
 * @return list<string>
 */
$t18InScope = static fn (array $classes): array => array_keys($t18Walk($classes));

/**
 * Every parameter in scope that does **not** carry the attribute.
 *
 * @param  list<string>  $classes
 * @return list<string>
 */
$t18Offenders = static fn (array $classes): array => array_keys(array_filter(
    $t18Walk($classes),
    static fn (bool $marked): bool => ! $marked,
));

it('finds classes to scan', function () use ($t18Files, $repoRoot): void {
    // Without this the scan below could pass by reflecting over nothing.
    expect(count($t18Files($repoRoot)))->toBeGreaterThan(100);
});

it('reaches parameters the rule is about', function () use ($t18Offenders): void {
    // The probe. A fixture class whose marked and unmarked `$password` parameters
    // are known must yield exactly the unmarked ones, or the scan proves nothing
    // about the real files: a reflection walk that silently skipped every method
    // would pass the test below by matching nothing.
    //
    // `traceUnmarked()` is in the list on purpose: it is the control for
    // `tests/Feature/Identity/SignInTraceTest.php`, which needs one parameter
    // whose value really does reach a stack trace.
    expect($t18Offenders([SensitiveProbe::class]))->toBe([
        SensitiveProbe::class.'::traceUnmarked($password)',
        SensitiveProbe::class.'::unmarked($password)',
    ]);
});

it('reaches the real sign-in path, marked', function () use ($t18Files, $t18InScope, $repoRoot): void {
    // The second probe, and the one that matters: the scan really resolves the
    // classes in the two trees and really sees the parameters this rule exists
    // for. Without it, every class could fail `class_exists` and the assertion
    // below would still be green.
    $inScope = $t18InScope($t18Files($repoRoot));

    expect($inScope)->toContain(VerifyCredentials::class.'::verify($email)')
        ->and($inScope)->toContain(VerifyCredentials::class.'::verify($password)')
        ->and($inScope)->toContain(VerifiesCredentials::class.'::verify($password)')
        ->and($inScope)->toContain(SetIdentityPassword::class.'::set($password)')
        ->and(count($inScope))->toBeGreaterThan(20);
});

it('marks every parameter that carries a credential or an address', function () use (
    $t18Files,
    $t18Offenders,
    $repoRoot,
): void {
    $offenders = array_values(array_filter(
        $t18Offenders($t18Files($repoRoot)),
        static fn (string $offender): bool => ! array_key_exists($offender, T18_ALLOWED_WITHOUT),
    ));

    // To add an entry to T18_ALLOWED_WITHOUT: say what the value really is and
    // why a stack trace may carry it. If it is a credential or an address, the
    // answer is the attribute.
    expect($offenders)->toBe([]);
});

it('keeps the reviewed list down to parameters that really lack the attribute', function () use (
    $t18Files,
    $t18Offenders,
    $repoRoot,
): void {
    // The pin cannot rot the other way either: an entry for a parameter that now
    // carries the attribute, or no longer exists, is a permission nobody needs.
    $found = $t18Offenders($t18Files($repoRoot));

    $stale = array_values(array_diff(array_keys(T18_ALLOWED_WITHOUT), $found));

    expect($stale)->toBe([]);
});

it('lets no closure take such a value unmarked', function () use ($repoRoot): void {
    // Closures have no class to reflect from, so this half is a token scan. It
    // looks for a `string $name` parameter on a `function (` or `fn (` where the
    // name is on the list, and requires the attribute on the same parameter.
    //
    // Comments are stripped first, which is `GuardCallBoundaryTest`'s rule: eight
    // files explain this boundary and have to name the attribute to do it.
    $offenders = [];

    foreach (['packages/core/src', 'skeleton/app'] as $tree) {
        $root = $repoRoot.'/'.$tree;

        if (! is_dir($root)) {
            continue;
        }

        /** @var iterable<SplFileInfo> $iterator */
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $code = implode('', array_map(
                static fn (array|string $token): string => is_array($token) ? $token[1] : $token,
                array_filter(
                    token_get_all((string) file_get_contents($file->getPathname())),
                    static fn (array|string $token): bool => ! is_array($token)
                        || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true),
                ),
            ));

            // Every closure's parameter list, then every parameter in it, split on
            // commas. No lookbehind: a negative lookbehind for the attribute would
            // have to span a variable amount of whitespace, and PCRE refuses a
            // variable-length one — a pattern that fails to compile returns false
            // from preg_match() and this scan would then pass by never matching.
            if (preg_match_all('/\b(?:function|fn)\s*\(([^)]*)\)/', $code, $signatures) === false) {
                continue;
            }

            foreach ($signatures[1] as $list) {
                foreach (explode(',', $list) as $parameter) {
                    foreach (T18_SENSITIVE_NAMES as $name) {
                        if (preg_match('/\??string\s+\$'.$name.'\b/', $parameter) !== 1) {
                            continue;
                        }

                        if (str_contains($parameter, 'SensitiveParameter')) {
                            continue;
                        }

                        $offenders[] = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1))
                            .': $'.$name;
                    }
                }
            }
        }
    }

    sort($offenders);

    expect($offenders)->toBe([]);
});

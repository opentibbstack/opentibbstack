<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use SensitiveParameter;

/**
 * The probe for `tests/Architecture/SensitiveParameterTest.php` (Phase 2 task
 * T18).
 *
 * That test walks every class under `packages/core/src` and `skeleton/app` by
 * reflection and asserts that no parameter carrying a credential or an address
 * is missing `#[SensitiveParameter]`. A reflection walk that silently reached
 * nothing — a wrong namespace, a `class_exists` that never fired, a method filter
 * that excluded everything — would pass that assertion by matching nothing. So
 * the scan is run once over this class first, and is expected to find exactly one
 * offender.
 *
 * It lives here rather than in the test file because PHPUnit reads a test file as
 * a test case, and rather than under `tests/Architecture/Fixtures` because those
 * are excluded from the classmap and read as text. `tests/` is not one of the
 * scanned trees, so {@see unmarked()} can never become a real offender.
 *
 * Nothing here is called. The values are parameter names and types and nothing
 * else.
 */
final class SensitiveProbe
{
    /**
     * In scope and marked: the scan must not report it.
     */
    public function marked(#[SensitiveParameter] string $password): void {}

    /**
     * In scope and unmarked: the one thing the scan must report.
     */
    public function unmarked(string $password): void {}

    /**
     * Out of scope twice over: a name that is not on the list, and a name that is
     * on it with a type that cannot carry a string into a stack trace.
     */
    public function notInScope(string $label, int $code): void {}

    /**
     * The stack trace of an exception raised inside a call with an **unmarked**
     * parameter.
     *
     * The control for `tests/Feature/Identity/SignInTraceTest.php`. PHP writes the
     * arguments of every frame into a trace, truncated at fifteen characters,
     * unless `zend.exception_ignore_args` is on — so with that setting off this
     * trace contains the value. A test that asserted only that a marked parameter
     * stays out of a trace would pass on a machine where the setting is on, having
     * proved nothing about the attribute, which is what this method exists to
     * catch.
     */
    public static function traceUnmarked(string $password): string
    {
        return (new RuntimeException('probe'))->getTraceAsString();
    }

    /**
     * The same, with the attribute.
     *
     * PHP replaces the argument with `Object(SensitiveParameterValue)` whatever
     * the setting says.
     */
    public static function traceMarked(#[SensitiveParameter] string $password): string
    {
        return (new RuntimeException('probe'))->getTraceAsString();
    }
}

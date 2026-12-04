<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\SubdomainRefusal;
use OpenTibbStack\Core\Exceptions\SubdomainRefused;

/*
 * The thrown form of a refusal (Phase 1 deliverable 3, task T4).
 *
 * The thing under test here is what does *not* come out: an exception message
 * reaches logs, error pages and bug reports, and the candidate is a host header
 * or a console argument (AGENTS.md rule 11).
 */

it('carries the refusal and uses its reason as the message', function (): void {
    $refused = SubdomainRefused::because(SubdomainRefusal::Reserved, 'www');

    expect($refused->refusal)->toBe(SubdomainRefusal::Reserved)
        ->and($refused->getMessage())->toBe(SubdomainRefusal::Reserved->reason())
        ->and($refused)->toBeInstanceOf(RuntimeException::class);
});

it('keeps the candidate out of the message', function (string $candidate): void {
    $refused = SubdomainRefused::because(SubdomainRefusal::IllegalCharacter, $candidate);

    expect($refused->getMessage())->toBe(SubdomainRefusal::IllegalCharacter->reason())
        ->and($refused->getMessage())->not->toContain($candidate);
})->with([
    'markup' => '<script>alert(1)</script>',
    'a forged log line' => "demo\nFAKE LOG LINE",
    'a plain name' => 'notareservedname',
]);

it('hands back a sanitised candidate with nothing outside [a-z0-9?-] in it', function (string $candidate): void {
    $safe = SubdomainRefused::because(SubdomainRefusal::IllegalCharacter, $candidate)->sanitizedCandidate();

    expect(preg_match('/\A[a-z0-9?-]*\z/D', $safe))->toBe(1)
        ->and($safe)->not->toContain('<')
        ->and($safe)->not->toContain('>')
        ->and($safe)->not->toContain("\n")
        ->and(strlen($safe))->toBeLessThanOrEqual(67);
})->with([
    'markup' => '<script>alert(1)</script>',
    'a forged log line' => "demo\nFAKE LOG LINE",
    'a null byte' => "de\0mo",
    'a carriage return' => "demo\r",
    'an accented letter' => 'démo',
    'capitals' => 'DEMO',
    'four kilobytes of padding' => [str_repeat('a', 4096)],
    'four kilobytes of markup' => [str_repeat('<b>', 1400)],
    'empty' => '',
]);

it('keeps the shape of a short candidate, replacing byte for byte', function (): void {
    // Recognisable on purpose: the operator who typed it has to be able to see
    // which character was the problem.
    expect(SubdomainRefused::because(SubdomainRefusal::IllegalCharacter, 'demo_1')->sanitizedCandidate())
        ->toBe('demo?1')
        ->and(SubdomainRefused::because(SubdomainRefusal::NotLowercase, 'Demo')->sanitizedCandidate())
        ->toBe('?emo')
        ->and(SubdomainRefused::because(SubdomainRefusal::Whitespace, ' demo ')->sanitizedCandidate())
        ->toBe('?demo?');
});

it('marks a candidate it had to cut, in the same characters as the rest', function (): void {
    // The cut marker is built from [a-z0-9?-] like everything else the method
    // returns, so a caller that escapes the value for one context does not
    // have to think about a second character class for the marker.
    $long = SubdomainRefused::because(SubdomainRefusal::TooLong, str_repeat('a', 200))->sanitizedCandidate();

    expect(strlen($long))->toBe(67)
        ->and($long)->toBe(str_repeat('a', 64).'-x-')
        ->and(preg_match('/\A[a-z0-9?-]*\z/D', $long))->toBe(1);
});

it('leaves a candidate of exactly 64 bytes uncut', function (): void {
    $sixtyFour = SubdomainRefused::because(SubdomainRefusal::TooLong, str_repeat('a', 64))->sanitizedCandidate();

    expect($sixtyFour)->toBe(str_repeat('a', 64))
        ->and(strlen($sixtyFour))->toBe(64);
});

it('does not keep the raw candidate anywhere on the exception', function (): void {
    // Nothing can reach the untrusted value by accident later: it is sanitised
    // in the factory and the raw string is not stored.
    $refused = SubdomainRefused::because(SubdomainRefusal::IllegalCharacter, '<script>');

    $values = array_map(
        static fn (ReflectionProperty $property): mixed => $property->getValue($refused),
        (new ReflectionClass(SubdomainRefused::class))->getProperties(),
    );

    foreach ($values as $value) {
        expect(is_string($value) && str_contains($value, '<'))->toBeFalse();
    }
});

it('is a final exception built on RuntimeException', function (): void {
    $exception = new ReflectionClass(SubdomainRefused::class);

    expect($exception->isFinal())->toBeTrue()
        ->and($exception->isSubclassOf(RuntimeException::class))->toBeTrue()
        ->and($exception->getConstructor()?->isPrivate())->toBeTrue();
});

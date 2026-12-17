<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\Permission;
use OpenTibbStack\Core\Enums\PermissionNameRefusal;
use OpenTibbStack\Core\Exceptions\PermissionNameRefused;

/*
 * The one copy of the permission-name grammar (Phase 2 deliverable 9, task T3).
 *
 * Every refusal is asserted on its PermissionNameRefusal case, never on the
 * message, so rewording a sentence does not rewrite this file and a test cannot
 * pass because two refusals happen to read alike.
 */

it('accepts a well-formed name', function (string $name): void {
    expect(Permission::named($name, 'A description.')->name)->toBe($name);
})->with([
    'the shape core itself uses' => 'core.roles.view',
    'a hyphenated owner' => 'patient-index.patients.export',
    'one letter per segment' => 'a.b.c',
    'digits after the first letter' => 'core.v2roles.view2',
    'hyphens inside every segment' => 'patient-index.care-plans.mark-complete',
    'exactly 120 bytes' => [str_repeat('a', 40).'.'.str_repeat('b', 39).'.'.str_repeat('c', 39)],
    'a segment of exactly 40 bytes' => [str_repeat('a', 40).'.b.c'],
]);

it('refuses a malformed name and names the most specific cause', function (
    string $name,
    PermissionNameRefusal $expected,
): void {
    expect(fn (): Permission => Permission::named($name, 'A description.'))
        ->toThrow(function (PermissionNameRefused $refused) use ($expected): void {
            expect($refused->refusal)->toBe($expected)
                ->and($refused->getMessage())->toBe($expected->reason());
        });
})->with([
    'empty' => ['', PermissionNameRefusal::Empty],
    // Whitespace is checked before case, so a padded capitalised name is
    // reported as the stray space and not as the capital: an author told their
    // name is not lowercase goes looking for the wrong thing.
    'padded' => [' core.roles.view ', PermissionNameRefusal::Whitespace],
    'padded and capitalised' => [' Core.Roles.View ', PermissionNameRefusal::Whitespace],
    'an embedded newline' => ["core.roles\n.view", PermissionNameRefusal::Whitespace],
    'a tab' => ["core.roles.\tview", PermissionNameRefusal::Whitespace],
    'one capital' => ['Core.roles.view', PermissionNameRefusal::NotLowercase],
    'all capitals' => ['CORE.ROLES.VIEW', PermissionNameRefusal::NotLowercase],
    'an underscore' => ['core.roles_view', PermissionNameRefusal::IllegalCharacter],
    'a slash' => ['core/roles/view', PermissionNameRefusal::IllegalCharacter],
    'a colon' => ['core:roles:view', PermissionNameRefusal::IllegalCharacter],
    'an accented letter' => ['core.rôles.view', PermissionNameRefusal::IllegalCharacter],
    'a null byte' => ["core.roles.\0view", PermissionNameRefusal::IllegalCharacter],
    'markup' => ['<script>alert(1)</script>', PermissionNameRefusal::IllegalCharacter],
    // 122 bytes: three maximum-length segments and two dots. The whole-name cap
    // is reached before the per-segment one, which is what makes it binding.
    '122 bytes' => [
        str_repeat('a', 40).'.'.str_repeat('b', 40).'.'.str_repeat('c', 40),
        PermissionNameRefusal::TooLong,
    ],
    'four kilobytes' => [str_repeat('a', 4096), PermissionNameRefusal::TooLong],
    'one segment' => ['core', PermissionNameRefusal::WrongSegmentCount],
    'two segments' => ['core.roles', PermissionNameRefusal::WrongSegmentCount],
    'four segments' => ['core.roles.view.all', PermissionNameRefusal::WrongSegmentCount],
    'four segments by a double dot' => ['core.roles..view.all', PermissionNameRefusal::WrongSegmentCount],
    'a double dot' => ['core..view', PermissionNameRefusal::EmptySegment],
    'a leading dot' => ['.roles.view', PermissionNameRefusal::EmptySegment],
    'a trailing dot' => ['core.roles.', PermissionNameRefusal::EmptySegment],
    'a 41-byte segment' => [str_repeat('a', 41).'.b.c', PermissionNameRefusal::SegmentTooLong],
    'a 41-byte last segment' => ['a.b.'.str_repeat('c', 41), PermissionNameRefusal::SegmentTooLong],
    'a leading digit' => ['1core.roles.view', PermissionNameRefusal::LeadingDigit],
    'a digit starting a later segment' => ['core.2roles.view', PermissionNameRefusal::LeadingDigit],
    'a leading hyphen' => ['-core.roles.view', PermissionNameRefusal::HyphenAtEdge],
    'a trailing hyphen on a segment' => ['core.roles-.view', PermissionNameRefusal::HyphenAtEdge],
    'a trailing hyphen on the name' => ['core.roles.view-', PermissionNameRefusal::HyphenAtEdge],
    'two hyphens in a row' => ['core.ro--les.view', PermissionNameRefusal::ConsecutiveHyphens],
    // Not a DNS label, so there is no punycode rule here. The pair of hyphens
    // catches it anyway, which is the whole reason the pair is refused.
    'a punycode-shaped owner' => ['xn--core.roles.view', PermissionNameRefusal::ConsecutiveHyphens],
]);

it('accepts a well-formed owner', function (string $owner): void {
    Permission::assertOwner($owner);
})->with([
    'the framework' => 'core',
    'a hyphenated module slug' => 'patient-index',
    'one letter' => 'a',
    'digits after the first letter' => 'module2',
    'exactly 40 bytes' => [str_repeat('a', 40)],
])->throwsNoExceptions();

it('refuses a malformed owner with the same vocabulary and its own clause', function (
    string $owner,
    PermissionNameRefusal $expected,
): void {
    expect(fn () => Permission::assertOwner($owner))
        ->toThrow(function (PermissionNameRefused $refused) use ($expected): void {
            expect($refused->refusal)->toBe($expected)
                ->and($refused->getMessage())->toBe(
                    'A provider owner is one segment of a permission name. '.$expected->reason(),
                );
        });
})->with([
    'empty' => ['', PermissionNameRefusal::Empty],
    'padded' => [' core ', PermissionNameRefusal::Whitespace],
    'capitalised' => ['Core', PermissionNameRefusal::NotLowercase],
    // A dot is outside the owner's alphabet, so an owner can never reach
    // WrongSegmentCount or EmptySegment: a dotted owner is an illegal
    // character, which is the more specific thing to say.
    'a dot' => ['core.roles', PermissionNameRefusal::IllegalCharacter],
    'an underscore' => ['patient_index', PermissionNameRefusal::IllegalCharacter],
    'an accented letter' => ['cöre', PermissionNameRefusal::IllegalCharacter],
    'a null byte' => ["co\0re", PermissionNameRefusal::IllegalCharacter],
    '41 bytes' => [str_repeat('a', 41), PermissionNameRefusal::SegmentTooLong],
    'a leading digit' => ['2core', PermissionNameRefusal::LeadingDigit],
    'a leading hyphen' => ['-core', PermissionNameRefusal::HyphenAtEdge],
    'a trailing hyphen' => ['core-', PermissionNameRefusal::HyphenAtEdge],
    'two hyphens in a row' => ['co--re', PermissionNameRefusal::ConsecutiveHyphens],
]);

it('keeps the candidate out of the message', function (string $candidate): void {
    $refused = PermissionNameRefused::name(PermissionNameRefusal::IllegalCharacter, $candidate);

    expect($refused->getMessage())->toBe(PermissionNameRefusal::IllegalCharacter->reason())
        ->and($refused->getMessage())->not->toContain($candidate);
})->with([
    'markup' => '<script>alert(1)</script>',
    'a forged log line' => "core\nFAKE LOG LINE",
    'a plain name' => 'notapermissionname',
]);

it('hands back a sanitised candidate with nothing outside [a-z0-9.?-] in it', function (string $candidate): void {
    $safe = PermissionNameRefused::name(PermissionNameRefusal::IllegalCharacter, $candidate)->sanitizedName();

    expect(preg_match('/\A[a-z0-9.?-]*\z/D', $safe))->toBe(1)
        ->and($safe)->not->toContain('<')
        ->and($safe)->not->toContain('>')
        ->and($safe)->not->toContain("\n")
        ->and(strlen($safe))->toBeLessThanOrEqual(123);
})->with([
    'markup' => '<script>alert(1)</script>',
    'a forged log line' => "core\nFAKE LOG LINE",
    'a null byte' => "co\0re.roles.view",
    'a carriage return' => "core.roles.view\r",
    'an accented letter' => 'core.rôles.view',
    'capitals' => 'CORE.ROLES.VIEW',
    'four kilobytes of padding' => [str_repeat('a', 4096)],
    'four kilobytes of markup' => [str_repeat('<b>', 1400)],
    'empty' => '',
]);

it('keeps the shape of a short candidate, replacing byte for byte', function (): void {
    // Recognisable on purpose: the author who typed it has to be able to see
    // which character was the problem.
    expect(PermissionNameRefused::name(PermissionNameRefusal::IllegalCharacter, 'core.roles_view')->sanitizedName())
        ->toBe('core.roles?view')
        ->and(PermissionNameRefused::name(PermissionNameRefusal::NotLowercase, 'Core.roles.view')->sanitizedName())
        ->toBe('?ore.roles.view')
        ->and(PermissionNameRefused::owner(PermissionNameRefusal::Whitespace, ' core ')->sanitizedName())
        ->toBe('?core?');
});

it('marks a candidate it had to cut, in the same characters as the rest', function (): void {
    $long = PermissionNameRefused::name(PermissionNameRefusal::TooLong, str_repeat('a', 400))->sanitizedName();

    expect(strlen($long))->toBe(123)
        ->and($long)->toBe(str_repeat('a', 120).'-x-')
        ->and(preg_match('/\A[a-z0-9.?-]*\z/D', $long))->toBe(1);
});

it('leaves a candidate of exactly 120 bytes uncut', function (): void {
    $name = str_repeat('a', 40).'.'.str_repeat('b', 39).'.'.str_repeat('c', 39);

    expect(PermissionNameRefused::name(PermissionNameRefusal::TooLong, $name)->sanitizedName())->toBe($name)
        ->and(strlen($name))->toBe(120);
});

it('does not keep the raw candidate anywhere on the exception', function (): void {
    $refused = PermissionNameRefused::name(PermissionNameRefusal::IllegalCharacter, '<script>');

    $values = array_map(
        static fn (ReflectionProperty $property): mixed => $property->getValue($refused),
        (new ReflectionClass(PermissionNameRefused::class))->getProperties(),
    );

    foreach ($values as $value) {
        expect(is_string($value) && str_contains($value, '<'))->toBeFalse();
    }
});

it('is a final exception built on RuntimeException', function (): void {
    $exception = new ReflectionClass(PermissionNameRefused::class);

    expect($exception->isFinal())->toBeTrue()
        ->and($exception->isSubclassOf(RuntimeException::class))->toBeTrue()
        ->and($exception->getConstructor()?->isPrivate())->toBeTrue();
});

it('gives every refusal a reason that names no candidate', function (PermissionNameRefusal $refusal): void {
    expect($refusal->reason())->not->toBeEmpty()
        ->and($refusal->reason())->toEndWith('.')
        ->and($refusal->reason())->not->toContain('[');
})->with(array_map(
    static fn (PermissionNameRefusal $case): array => [$case],
    PermissionNameRefusal::cases(),
));

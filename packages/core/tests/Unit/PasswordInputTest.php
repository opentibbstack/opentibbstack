<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PasswordInput;
use OpenTibbStack\Core\Identity\PasswordRefusal;

/*
 * What may be stored as a password (Phase 2 deliverable 3, task T9).
 *
 * The checks and their order, with no application, no database and no hasher —
 * the shape `EmailAddressInputTest` sets for the address beside it.
 *
 * This is not the password policy. Rules are deliverable 14 (task T18) and the
 * breached-password check is task T19. What is here is a length floor and three
 * cases where the stored value would not be the value that was typed.
 *
 * The values below are committed fixtures and are credentials for nothing.
 */

it('accepts a password at the floor and above it', function (string $password): void {
    $input = PasswordInput::of($password);

    expect($input->isAcceptable())->toBeTrue()
        ->and($input->refusal)->toBeNull()
        // Never folded: what was typed is what will be hashed.
        ->and($input->password)->toBe($password);
})->with([
    'exactly twelve characters' => ['twelvechars!'],
    'a passphrase' => ['correct horse battery staple'],
    'leading and trailing spaces, which are characters' => ['  spaces around  '],
    'twelve characters of accented letters' => ['ààààààààààà à'],
    'exactly seventy-two bytes' => [str_repeat('a', 72)],
]);

it('refuses what it cannot store, by case', function (string $password, PasswordRefusal $refusal): void {
    $input = PasswordInput::of($password);

    expect($input->isAcceptable())->toBeFalse()
        ->and($input->refusal)->toBe($refusal)
        ->and($input->password)->toBeNull();
})->with([
    'nothing' => ['', PasswordRefusal::Blank],
    'eleven characters' => ['elevenchars', PasswordRefusal::TooShort],
    'eleven spaces, which are eleven characters' => ['           ', PasswordRefusal::TooShort],
    'invalid UTF-8' => ["twelve chars\xB1\x31", PasswordRefusal::Encoding],
    'a NUL byte' => ["twelve chars\0here", PasswordRefusal::Nul],
    'seventy-three bytes' => [str_repeat('a', 73), PasswordRefusal::TooLong],
    'seventy-three bytes of accented letters' => [str_repeat('à', 37), PasswordRefusal::TooLong],
]);

it('never trims', function (): void {
    // Trimming would store something the person did not choose and cannot
    // retype. The address beside it is folded on purpose, because a lookup has
    // to find it again; a password is only ever compared against its own hash.
    expect(PasswordInput::of('  twelvechars!  ')->password)->toBe('  twelvechars!  ');
});

it('counts characters and bytes separately', function (): void {
    // The floor is in characters and the ceiling is in bytes, because bcrypt
    // counts bytes: a 72-character passphrase of accented letters is more than
    // 72 bytes.
    $input = PasswordInput::of('ààààààààààà à');

    expect($input->characters)->toBe(13)
        ->and($input->bytes)->toBe(25);
});

it('reports no character count for invalid UTF-8, because there is none to report', function (): void {
    $input = PasswordInput::of("twelve chars\xB1\x31");

    expect($input->characters)->toBe(0)
        // Bytes are always countable, and are what the refusal above is about.
        ->and($input->bytes)->toBeGreaterThan(0);
});

it('checks encoding before it counts anything', function (): void {
    // Order matters: mb_strlen() on invalid UTF-8 is not a measurement, so a
    // value that is both invalid and short must be refused as invalid.
    expect(PasswordInput::of("\xB1\x31")->refusal)->toBe(PasswordRefusal::Encoding);
});

it('checks the NUL byte before the length floor', function (): void {
    // A short value with a NUL byte is refused as a NUL byte, because that is
    // the thing the operator has to fix and because the hasher would otherwise
    // throw a sentence about bcrypt not being supported.
    expect(PasswordInput::of("ab\0")->refusal)->toBe(PasswordRefusal::Nul);
});

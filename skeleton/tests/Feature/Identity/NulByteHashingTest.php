<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;

/*
 * What PHP and the framework really do with a NUL byte in a password
 * (Phase 2 task T9).
 *
 * OTS refuses a NUL byte before anything hashes one — OpenTibbStack\Core\Identity\PasswordInput
 * does it for the writer and for the sign-in path alike — so nothing here
 * changes behaviour. This file exists because the *reason* for that refusal was
 * written from the documentation rather than from a measurement, and
 * PasswordRefusal::Nul and the task report both point at it. A reader of either
 * can see the observed answer here rather than being asked to trust a sentence.
 *
 * ## Why this calls password_hash() directly
 *
 * Because the framework's wrapper is the thing being measured. BcryptHasher::make()
 * wraps password_hash() in `catch (Error)` and rethrows every Error — a ValueError
 * included — as RuntimeException('Bcrypt hashing not supported.'), so asking the
 * framework alone cannot tell "PHP refused this value" from "this build has no
 * bcrypt". AGENTS.md rule 14 is about application code reaching for cryptographic
 * primitives instead of the framework service; this is a test that records what the
 * framework service hides, writes nothing, stores nothing and hashes no real
 * credential.
 *
 * ## It is a Feature test because two of its three cases need an application
 *
 * The first draft sat in tests/Unit, where Pest binds no TestCase and no
 * application exists, so every `Hash::` call threw
 * RuntimeException('A facade root has not been set.') — and one assertion passed
 * because the expected class name happened to be RuntimeException. Measuring
 * nothing and passing is worse than failing, so the file lives here, where the
 * framework half is really the framework. It touches no database.
 *
 * Measured on this machine, PHP 8.4 (Windows, nts). A PHP or framework release
 * that changes an answer fails this file, which is the point: the sentence in
 * PasswordRefusal::Nul is then wrong and must be rewritten, not the refusal.
 */

/**
 * What one call did, as a short slug rather than a thrown object.
 */
function t9Outcome(Closure $call): string
{
    try {
        $value = $call();
    } catch (Throwable $thrown) {
        return $thrown::class;
    }

    return is_string($value) ? 'string' : get_debug_type($value);
}

it('records what password_hash does with a NUL byte', function (): void {
    // Observed: bcrypt refuses the value outright and password_hash() throws
    // ValueError. It does not truncate at the NUL and it does not return false.
    expect(t9Outcome(static fn (): mixed => password_hash(
        "twelve chars\0here",
        PASSWORD_BCRYPT,
        ['cost' => 4],
    )))->toBe(ValueError::class)
        // The control: the same value without the NUL byte hashes normally, so
        // the refusal above is about the NUL and not about the cost or the
        // length.
        ->and(t9Outcome(static fn (): mixed => password_hash(
            'twelve charshere',
            PASSWORD_BCRYPT,
            ['cost' => 4],
        )))->toBe('string');
});

it('records what password_verify does with a NUL byte', function (): void {
    $hash = (string) password_hash('twelve charshere', PASSWORD_BCRYPT, ['cost' => 4]);

    // Observed: password_verify() does not throw. It answers false, which is why
    // a NUL byte could never be used to match a hash made from the bytes before
    // it.
    expect(t9Outcome(static fn (): mixed => password_verify("twelve chars\0here", $hash)))
        ->toBe('bool')
        ->and(password_verify("twelve chars\0here", $hash))->toBeFalse()
        ->and(password_verify('twelve charshere', $hash))->toBeTrue();
});

it('records what the framework hasher turns that into', function (): void {
    // The sentence PasswordRefusal::Nul names: BcryptHasher::make() catches the
    // ValueError above and rethrows it as a RuntimeException whose message says
    // bcrypt is not supported — which would send an operator looking for a
    // broken PHP build rather than at what they pasted. That is why OTS refuses
    // the byte first.
    $thrown = null;

    try {
        Hash::make("twelve chars\0here");
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown?->getMessage())->toBe('Bcrypt hashing not supported.');

    // Checking one, by contrast, is an ordinary false: the throw is on the way
    // in, not on the way back.
    expect(Hash::check("twelve chars\0here", Hash::make('twelve charshere')))->toBeFalse();
});

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\VerifyTotp;

/*
 * RFC 6238, against the RFC's own test vectors (Phase 2 deliverable 5, decision
 * 0020, task T12).
 *
 * The reason decision 0020 could reject a package: the algorithm is a published
 * specification with published vectors, so "our own implementation" is a claim
 * that can be checked rather than trusted. These are RFC 6238 Appendix B, the
 * SHA1 rows, with the shared secret the RFC uses.
 *
 * The RFC prints eight-digit codes. OTS issues six (decision 0020 section 3), and
 * a six-digit code is the last six digits of the eight-digit one, because both
 * come from the same dynamic truncation modulo a power of ten. Both are written
 * below so the arithmetic is visible rather than asserted from a table nobody
 * can trace.
 *
 * No application, no database and no container: this class takes nothing in and
 * reads nothing out.
 *
 * The secret here is the RFC's. It is a credential for nothing — it is printed in
 * a public standards document — which is why it may be a committed fixture at all
 * (AGENTS.md rule 11).
 */

/**
 * The RFC's 20-byte secret, "12345678901234567890", Base32 encoded.
 */
const T12_RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

function t12Totp(): Totp
{
    return new Totp;
}

it('matches every SHA1 test vector in RFC 6238 Appendix B', function (
    int $timestamp,
    string $eightDigits,
    string $sixDigits,
): void {
    // The six-digit code is the last six of the eight the RFC prints.
    expect(substr($eightDigits, -6))->toBe($sixDigits);

    $totp = t12Totp();

    expect($totp->codeFor(T12_RFC_SECRET, $totp->step($timestamp)))->toBe($sixDigits);
})->with([
    '59' => [59, '94287082', '287082'],
    '1111111109' => [1111111109, '07081804', '081804'],
    '1111111111' => [1111111111, '14050471', '050471'],
    '1234567890' => [1234567890, '89005924', '005924'],
    '2000000000' => [2000000000, '69279037', '279037'],
    // Past 2**32 seconds, which is where an implementation that packed the
    // counter as 32 bits would start answering wrongly.
    '20000000000' => [20000000000, '65353130', '353130'],
]);

it('divides time into thirty-second steps', function (): void {
    $totp = t12Totp();

    expect($totp->step(0))->toBe(0)
        ->and($totp->step(29))->toBe(0)
        ->and($totp->step(30))->toBe(1)
        ->and($totp->step(59))->toBe(1)
        ->and($totp->step(60))->toBe(2);
});

it('answers six ASCII digits, zero padded, for every step in a long run', function (): void {
    $totp = t12Totp();

    // A code whose integer form is short must still be six characters, or a
    // comparison against it short-circuits on length. One run of 2000 steps is
    // enough to meet several: one in ten codes is under 100000.
    $padded = 0;

    for ($step = 0; $step < 2000; $step++) {
        $code = $totp->codeFor(T12_RFC_SECRET, $step);

        expect($code)->toHaveLength(Totp::DIGITS)
            ->and($code)->toMatch('/^[0-9]{6}$/');

        if ($code[0] === '0') {
            $padded++;
        }
    }

    // Not a distribution test: it asserts that the run really met the case the
    // padding exists for, so the loop above cannot pass vacuously.
    expect($padded)->toBeGreaterThan(0);
});

it('generates a 160-bit secret over the Base32 alphabet, and a different one each time', function (): void {
    $totp = t12Totp();

    $first = $totp->newSecret();
    $second = $totp->newSecret();

    // 20 bytes is 160 bits is 32 Base32 characters with nothing left over, so
    // there is no padding and no partial final character.
    expect($first)->toHaveLength(32)
        ->and(intdiv(Totp::SECRET_BYTES * 8, 5))->toBe(32)
        ->and(strspn($first, Totp::ALPHABET))->toBe(32)
        ->and($first)->not->toContain('=')
        ->and($first)->not->toBe($second);
});

it('round-trips a secret it generated', function (): void {
    $totp = t12Totp();

    $secret = $totp->newSecret();

    // The decode is private, so the round trip is read through the one thing
    // that depends on it: the same secret and the same step give the same code,
    // and a secret written in lower case decodes to the same bytes.
    expect($totp->codeFor($secret, 1))->toBe($totp->codeFor(strtolower($secret), 1));
});

it('refuses a secret that is not Base32, naming the alphabet and never the value', function (string $secret): void {
    try {
        t12Totp()->codeFor($secret, 1);

        $thrown = null;
    } catch (InvalidArgumentException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($thrown?->getMessage())->toContain('Base32')
        // The value being refused is the thing being protected.
        ->and($thrown?->getMessage())->not->toContain($secret === '' ? 'NEVER-MATCHES' : $secret);
})->with([
    'empty' => [''],
    'a digit outside the alphabet' => ['GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJ1'],
    'zero, which Base32 does not use' => ['GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJ0'],
    'padding' => ['GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ===='],
    'a space' => ['GEZD GNBV GY3T QOJQ'],
    'base64 of something' => ['SGVsbG8gd29ybGQ='],
]);

it('builds a provisioning URI that carries the parameters and no address', function (): void {
    $uri = t12Totp()->provisioningUri(T12_RFC_SECRET, 'identity:7', 'OpenTibbStack');

    // The colon between the issuer and the label is the Key URI format's own
    // separator and stays literal; the colon inside the label is escaped, which
    // is what keeps "identity:7" one label rather than two.
    expect($uri)->toStartWith('otpauth://totp/OpenTibbStack:identity%3A7?')
        ->and($uri)->toContain('secret='.T12_RFC_SECRET)
        ->and($uri)->toContain('issuer=OpenTibbStack')
        ->and($uri)->toContain('algorithm=SHA1')
        ->and($uri)->toContain('digits=6')
        ->and($uri)->toContain('period=30')
        // Decision 0020 section 4: the label is identity:<id>, so no address can
        // reach this URL (AGENTS.md rule 11).
        ->and($uri)->not->toContain('@');
});

it('fixes the parameters decision 0020 fixed, in one place each', function (): void {
    // A deployment that could change these could lock every already-enrolled
    // authenticator on the platform out at once, so they are constants and not
    // configuration. The code length the input validator checks against is read
    // here too: the two live in different classes on purpose, and this is what
    // stops them drifting apart.
    expect(Totp::ALGORITHM)->toBe('sha1')
        ->and(Totp::DIGITS)->toBe(6)
        ->and(Totp::PERIOD)->toBe(30)
        ->and(Totp::SECRET_BYTES)->toBe(20)
        ->and(VerifyTotp::CODE_LENGTH)->toBe(Totp::DIGITS)
        ->and(VerifyTotp::STEP_WINDOW)->toBe(1);
});

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use OpenTibbStack\Core\Identity\EnrolmentQrCode;

/*
 * The QR image of a provisioning URI (Phase 2 deliverable 5, decision 0020
 * section 2, task T12a).
 *
 * What this file proves: the path holds only the characters the Blade template
 * may render, the size is the matrix width plus a quiet zone on every side, the
 * same URI gives the same image and a different secret gives a different one,
 * and — the assertion that actually says the picture is a QR code — the matrix
 * rebuilt from the path is module for module the matrix the package's own
 * encoder produces for the same URI.
 *
 * This file names `BaconQrCode\…` and is allowed to: `tests/` is outside the
 * scan in `skeleton/tests/Architecture/QrLibraryBoundaryTest.php`, for the
 * reason that file gives. A test that could not name the library could not prove
 * the matrix it compares against.
 *
 * **Pest cannot scan the image.** Nothing here, and nothing in the suite, points
 * a camera at a screen: what is proved is that the path draws the encoder's
 * matrix. That the matrix a phone sees is the account it enrols is checked by
 * Max, by hand, with a phone and a real authenticator app.
 *
 * What an unencodable URI does — an absent image and a working page, with
 * neither the secret nor the URI in the log — is in
 * `skeleton/tests/Feature/Identity/TotpEnrolmentQrTest.php`: it reports through
 * the framework handler, and the tests in this directory run on a plain PHPUnit
 * case with no application behind them.
 *
 * No secret here is a credential for anything: the URIs are fixtures with
 * constant Base32 in them, under a label that is an id and never an address
 * (decision 0020 section 4).
 */

/**
 * A provisioning URI in the shape `Totp::provisioningUri()` builds, without
 * calling it: this file is about the picture and not about the URI.
 */
$uriFor = static fn (string $secret): string => 'otpauth://totp/OTS%20Dev:identity%3A7?'
    .'secret='.$secret.'&issuer=OTS%20Dev&algorithm=SHA1&digits=6&period=30';

/**
 * The matrix the path draws, as rows of booleans.
 *
 * The path is read back the way a renderer would: every
 * `M<x> <y>h<run>v1h-<run>z` rectangle fills `run` modules of row `y` starting at
 * column `x`. Nothing is inferred — a command the pattern does not recognise
 * leaves the matrix short and fails the comparison rather than being skipped.
 *
 * @return list<list<bool>>
 */
$fromPath = static function (string $path, int $size, int $quietZone): array {
    $matrix = array_fill(0, $size, array_fill(0, $size, false));

    $commands = preg_match_all(
        '/M(\d+) (\d+)h(\d+)v1h-(\d+)z/',
        $path,
        $matches,
        PREG_SET_ORDER,
    );

    expect($commands)->toBeGreaterThan(0);

    $consumed = 0;

    foreach ($matches as $match) {
        $x = (int) $match[1];
        $y = (int) $match[2];
        $run = (int) $match[3];

        // The two widths in one rectangle are the same number written twice. A
        // mismatch would be a rectangle that does not close.
        expect((int) $match[4])->toBe($run);

        for ($column = 0; $column < $run; $column++) {
            $matrix[$y - $quietZone][$x - $quietZone + $column] = true;
        }

        $consumed += strlen($match[0]);
    }

    // Every character of the path belongs to a rectangle this loop understood.
    expect($consumed)->toBe(strlen($path));

    return $matrix;
};

it('draws a path of only the characters the template may render', function () use ($uriFor): void {
    $qr = (new EnrolmentQrCode)->forUri($uriFor('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'));

    // Digits, spaces, minus signs, and M, h, v and z. Nothing else, so that
    // escaping the value in Blade cannot change it and the page needs no raw
    // output (AGENTS.md rule 22).
    expect($qr)->not->toBeNull()
        ->and($qr['path'])->toMatch('/^[0-9 \-Mhvz]+$/')
        ->and($qr['path'])->not->toContain('<')
        ->and($qr['path'])->not->toContain('"');
});

it('sizes the viewBox as the matrix plus a quiet zone on every side', function () use ($uriFor): void {
    $uri = $uriFor('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');

    $qr = (new EnrolmentQrCode)->forUri($uri);

    $width = Encoder::encode($uri, ErrorCorrectionLevel::M())->getMatrix()->getWidth();

    expect($qr)->not->toBeNull()
        ->and($qr['size'])->toBe($width + 2 * EnrolmentQrCode::QUIET_ZONE)
        // A QR symbol's dimension is 4 × version + 17, so an odd number, and the
        // quiet zone adds eight. The probe: without it a matrix of width zero
        // would satisfy the arithmetic above.
        ->and($width)->toBeGreaterThan(20);
});

it('gives the same image for the same URI, and a different one for a different secret', function () use ($uriFor): void {
    $code = new EnrolmentQrCode;

    $first = $code->forUri($uriFor('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'));
    $again = $code->forUri($uriFor('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'));
    $other = $code->forUri($uriFor('KRSXG5BAKBSWY3DPEHPK3PXPJBSWY3DP'));

    // Same in, same out: the enrolment screen is reloadable, and a picture that
    // changed per page view would be a picture of a secret nobody's app matches.
    expect($again)->toBe($first)
        ->and($other)->not->toBeNull()
        ->and($other['path'])->not->toBe($first['path']);
});

it('draws the matrix the encoder gives, module for module', function () use ($uriFor, $fromPath): void {
    $uri = $uriFor('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');

    $qr = (new EnrolmentQrCode)->forUri($uri);

    expect($qr)->not->toBeNull();

    $matrix = Encoder::encode($uri, ErrorCorrectionLevel::M())->getMatrix();
    $width = $matrix->getWidth();

    $drawn = $fromPath($qr['path'], $width, EnrolmentQrCode::QUIET_ZONE);

    $dark = 0;

    for ($y = 0; $y < $width; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $expected = $matrix->get($x, $y) === 1;

            // One assertion per module rather than a whole-matrix comparison, so
            // a failure names the module that differs.
            expect($drawn[$y][$x])->toBe(
                $expected,
                "Module [{$x},{$y}] differs from the encoder's matrix.",
            );

            $dark += $expected ? 1 : 0;
        }
    }

    // The probe for the loop: a matrix of all-light modules would pass every
    // assertion above. Three finder patterns alone are 3 × 33 dark modules.
    expect($dark)->toBeGreaterThan(99);
});

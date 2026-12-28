<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The QR image of an `otpauth://` provisioning URI (Phase 2 deliverable 5,
 * decision 0020, task T12a).
 *
 * Decision 0020 section 2 left a QR image to a separate approval under
 * AGENTS.md rule 4, because an image needs a library. Max approved
 * `bacon/bacon-qr-code` ^3.1 on 2026-12-28 and this is the one class that may
 * name it: `skeleton/tests/Architecture/QrLibraryBoundaryTest.php` pins that,
 * in the shape `PasskeyLibraryBoundaryTest` set for the WebAuthn library.
 *
 * ## Only the encoder, never a renderer
 *
 * The package ships writers, renderers and image back ends for SVG, EPS, GD and
 * Imagick. None of them is used. The only thing taken from it is
 * {@see Encoder::encode()}, which answers the module matrix — the part that is
 * the QR specification — and the matrix is turned into path data here. That is
 * deliberate on three counts:
 *
 *  1. The renderers reach for `ext-gd`, `ext-imagick` and a font loader for
 *     their label support. The encoder reaches for nothing.
 *  2. The SVG back end emits markup, and markup from a library is markup this
 *     repository has not read. What leaves this class is **data** — a width and
 *     a path string — which the Blade template renders with ordinary escaped
 *     output (AGENTS.md rule 22). There is no `{!! !!}` anywhere on the
 *     enrolment page and nothing in it is a data URI.
 *  3. A smaller surface is a smaller thing to keep reviewing. The matrix is one
 *     method call; a renderer stack is eleven classes and two optional
 *     extensions.
 *
 * ## What comes out, and what it is worth
 *
 * `array{size: int, path: string}`. `size` is the matrix width plus a quiet zone
 * of {@see QUIET_ZONE} modules on every side, which is the SVG `viewBox` extent
 * in module units; the template decides how many CSS pixels a module is worth.
 * `path` is SVG path data holding nothing but digits, spaces, minus signs and
 * the letters `M`, `h`, `v` and `z` — one `M … h … v1 h-… z` rectangle per **run**
 * of touching dark modules in a row, rather than one per module, which is about
 * a third of the characters for the same picture.
 *
 * The value is a **credential**, on the same terms as the secret and the URI it
 * is made from: a photograph of it enrols an authenticator app. Render it and
 * nothing else — never log it, never put it in an exception message, a cache key
 * or a queue payload (AGENTS.md rule 11), and send `Cache-Control: no-store` on
 * any response that carries it (decision 0020).
 *
 * ## It never throws, and it never says why
 *
 * Every failure answers null, and the page then works exactly as it did before
 * this task: the setup key and the URI as text. An image is a convenience and
 * must not be able to take the enrolment screen down.
 *
 * What is reported is the **class** of what went wrong and nothing else. Not the
 * exception, not its message, not the URI and not the secret inside it: the
 * package's `WriterException` messages quote the content they failed on, so
 * reporting the exception itself would be the whole provisioning URI in a log
 * line (AGENTS.md rule 11). The class name alone is enough to tell a misread
 * encoding from a missing version from an out-of-memory, which is all an
 * operator needs before reading this docblock.
 *
 * Internal (decision 0014 section 3): the layer map's `CoreInternal` collector
 * takes everything under `OpenTibbStack\Core\` that is not a published
 * namespace. The published way in is
 * `OpenTibbStack\Core\Contracts\VerifiesSecondFactor::beginEnrolment()`.
 */
final class EnrolmentQrCode
{
    /**
     * How many light modules surround the code on every side.
     *
     * Four, which is the quiet zone ISO/IEC 18004 requires for a QR symbol. Less
     * than four and a scanner may fail to find the finder patterns against a
     * busy background; it is part of the symbol and not padding.
     */
    public const int QUIET_ZONE = 4;

    /**
     * The error correction level, as the package names it.
     *
     * `M`, about 15% recovery. A provisioning URI is around 120 characters, so
     * `L` would also fit in a small symbol, but `M` is what authenticator apps
     * are fed by every other issuer and it survives a phone camera held at an
     * angle over a glossy screen. `Q` and `H` cost modules — a denser symbol for
     * the same content — for recovery nobody needs from a screen that is not
     * damaged or printed.
     */
    public const string ERROR_CORRECTION = 'M';

    /**
     * The image for one provisioning URI, or null when it cannot be made.
     *
     * @param  string  $uri  The `otpauth://` URI. A credential: it carries the
     *                       secret. Never logged, never put in a message.
     * @return array{size: int, path: string}|null The `viewBox` extent in module
     *                                             units and the path data. A
     *                                             credential on the same terms
     *                                             as the URI.
     */
    public function forUri(#[SensitiveParameter] string $uri): ?array
    {
        try {
            $matrix = Encoder::encode($uri, ErrorCorrectionLevel::M())->getMatrix();

            $width = $matrix->getWidth();

            // A QR symbol is square by definition, and the package builds the
            // matrix from one dimension. Answering null rather than trusting one
            // side: `size` is used for both axes of the viewBox, and a
            // non-square matrix would silently crop or stretch the picture.
            if ($width < 1 || $matrix->getHeight() !== $width) {
                return null;
            }

            $path = '';

            for ($y = 0; $y < $width; $y++) {
                // The run of dark modules ending at the current column, so that
                // modules touching in one row become one rectangle.
                $run = 0;

                for ($x = 0; $x < $width; $x++) {
                    if ($matrix->get($x, $y) === 1) {
                        $run++;

                        continue;
                    }

                    if ($run > 0) {
                        $path .= $this->rectangle($x - $run, $y, $run);
                        $run = 0;
                    }
                }

                if ($run > 0) {
                    // A run that reaches the last column of the row.
                    $path .= $this->rectangle($width - $run, $y, $run);
                }
            }

            if ($path === '') {
                // Unreachable: every QR symbol carries three finder patterns. An
                // empty path would render as a blank white square, which looks
                // like a scannable code and is not one, so it is answered as the
                // absence it is.
                return null;
            }

            return [
                'size' => $width + 2 * self::QUIET_ZONE,
                'path' => $path,
            ];
        } catch (Throwable $exception) {
            // The class and nothing else: see the class docblock.
            report(new RuntimeException(
                'The authenticator QR image could not be built ['.$exception::class.'].',
            ));

            return null;
        }
    }

    /**
     * One run of dark modules as a closed rectangle, offset by the quiet zone.
     *
     * `M<x> <y>h<run>v1h-<run>z`: move to the top-left corner, draw the width,
     * drop one module, draw back, close. Relative `h` and `v` rather than
     * absolute `H`/`V`, because the return leg is then the width again with a
     * minus in front of it instead of a second coordinate to compute — shorter,
     * and the only characters it can produce are the ones the architecture test
     * allows.
     */
    private function rectangle(int $x, int $y, int $run): string
    {
        return 'M'.($x + self::QUIET_ZONE).' '.($y + self::QUIET_ZONE)
            .'h'.$run.'v1h-'.$run.'z';
    }
}

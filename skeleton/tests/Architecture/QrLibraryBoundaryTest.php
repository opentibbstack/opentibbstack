<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\EnrolmentQrCode;

/*
 * One class may name the QR library (Phase 2 deliverable 5, decision 0020
 * section 2, task T12a).
 *
 * Shaped after `PasskeyLibraryBoundaryTest`, and a Pest test for the same
 * reasons that file gives: what has to be enforced is a dependency boundary —
 * who may name the library — which is a question about source files, and
 * `phpstan-disallowed.neon` cannot answer it (the library's own code is in
 * `vendor/`, which `phpstan.neon` does not analyse) and Deptrac cannot either (a
 * vendor class lands in "uncovered" rather than in any layer, so a rule about it
 * would never fire).
 *
 * ## What is enforced
 *
 *  1. Exactly one OTS class names `BaconQrCode\…`, and it is
 *     `OpenTibbStack\Core\Identity\EnrolmentQrCode`.
 *  2. Nothing in OTS names the package's renderers, writers or image back ends.
 *     Only the encoder is used, which is the part that is the QR specification;
 *     the renderers reach for `ext-gd`, `ext-imagick` and a font loader, and
 *     `SvgImageBackEnd` emits markup this repository has not read. Switching any
 *     of them on needs a new decision.
 *  3. The path data that leaves `EnrolmentQrCode` holds nothing but the
 *     characters the Blade template is allowed to render.
 *
 * `tests/` is not scanned, exactly as in the passkey file: a test may name
 * whatever it is testing, and `EnrolmentQrCodeTest` has to run the package's own
 * encoder to prove the matrix it compares against.
 */

$repoRoot = dirname(__DIR__, 3);

/**
 * Every PHP file OTS ships, as a path relative to the repository root.
 *
 * The skeleton's app and every package's source. Not `vendor/`, which is the
 * library itself, and not `tests/`.
 *
 * @return list<string>
 */
$sourceFiles = static function (string $repoRoot): array {
    $roots = [
        $repoRoot.'/skeleton/app',
        $repoRoot.'/packages/core/src',
        $repoRoot.'/packages/ui/src',
        $repoRoot.'/packages/modules',
    ];

    $files = [];

    foreach ($roots as $root) {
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
 * The files whose contents match a pattern.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
$matching = static function (array $files, string $pattern, string $repoRoot): array {
    $found = [];

    foreach ($files as $file) {
        $contents = file_get_contents($repoRoot.'/'.$file);

        if (is_string($contents) && preg_match($pattern, $contents) === 1) {
            $found[] = $file;
        }
    }

    return $found;
};

it('finds a source tree to scan for the QR library', function () use ($sourceFiles, $repoRoot): void {
    // Without this the scans below could pass by reading no files at all.
    expect(count($sourceFiles($repoRoot)))->toBeGreaterThan(50);
});

it('lets exactly one class name the QR library', function () use ($sourceFiles, $matching, $repoRoot): void {
    // `use BaconQrCode\…` and `BaconQrCode\…::class`, which are the ways a file
    // takes a dependency on it. A mention in a comment is not one, and the
    // comment in every other file that explains the boundary must not trip the
    // rule it explains, which is why the pattern is anchored to those two forms.
    $named = $matching(
        $sourceFiles($repoRoot),
        '/(^\s*use\s+BaconQrCode\\\\[A-Za-z0-9_\\\\]+\s*(?:as\s+[A-Za-z0-9_]+\s*)?;)|(BaconQrCode\\\\[A-Za-z0-9_\\\\]+::class)/m',
        $repoRoot,
    );

    expect($named)->toBe(['packages/core/src/Identity/EnrolmentQrCode.php']);
});

it('finds the QR library in the one class that is allowed to name it', function () use ($matching, $repoRoot): void {
    // The probe for the scan above: it asserts on a one-item list, so without
    // this it could pass by matching nothing at all.
    expect($matching(
        ['packages/core/src/Identity/EnrolmentQrCode.php'],
        '/^\s*use\s+BaconQrCode\\\\/m',
        $repoRoot,
    ))->toBe(['packages/core/src/Identity/EnrolmentQrCode.php']);
});

it('names no renderer, writer or image back end anywhere', function () use ($sourceFiles, $matching, $repoRoot): void {
    // Only the encoder is used. The renderers reach for ext-gd, ext-imagick and
    // a font loader, and the SVG back end emits markup; what leaves OTS is data,
    // which the template escapes.
    $named = $matching(
        $sourceFiles($repoRoot),
        '/\b(BaconQrCode\\\\Writer|ImageRenderer|GDLibRenderer|PlainTextRenderer|RendererStyle'
        .'|SvgImageBackEnd|EpsImageBackEnd|ImagickImageBackEnd|ImageBackEndInterface)\b/',
        $repoRoot,
    );

    expect($named)->toBe([]);
});

it('draws a path the template may render, with the quiet zone decision 0020 fixed', function (): void {
    // The characters are the contract between this class and the Blade
    // template: the template renders the path with ordinary escaped output, and
    // escaping leaves every one of these alone.
    $qr = (new EnrolmentQrCode)->forUri('otpauth://totp/OTS:identity%3A1?secret=AAAAAAAAAAAAAAAA');

    expect($qr)->not->toBeNull()
        ->and($qr['path'])->toMatch('/^[0-9 \-Mhvz]+$/')
        ->and(EnrolmentQrCode::QUIET_ZONE)->toBe(4)
        ->and(EnrolmentQrCode::ERROR_CORRECTION)->toBe('M');
});

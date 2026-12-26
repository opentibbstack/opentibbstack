<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PasskeyCeremonies;

/*
 * One class may name the WebAuthn library (Phase 2 deliverable 5, decision 0021
 * section 2, task T13).
 *
 * ## Why this is a Pest test and not a PHPStan rule
 *
 * `skeleton/phpstan-disallowed.neon` bans the cryptographic primitives OTS must
 * not call, and the obvious thought is to ban the library's namespace there too.
 * It would enforce nothing: the library calls `openssl_*` inside `vendor/`, which
 * `phpstan.neon` does not analyse, so the ban would look like a rule and check
 * none of the code it was aimed at. What has to be enforced is a **dependency
 * boundary** — who may name the library — and that is a question about source
 * files, which is what this file reads.
 *
 * It is also not a Deptrac layer: Deptrac's layers are OTS namespaces, and a
 * vendor class lands in "uncovered" rather than in any layer, so a violation
 * there would never fire.
 *
 * ## What is enforced
 *
 *  1. Exactly one OTS class names `Webauthn\…`, and it is
 *     `OpenTibbStack\Core\Identity\PasskeyCeremonies`.
 *  2. The attestation support is the none-only manager: no other
 *     `*AttestationStatementSupport` is named anywhere in OTS.
 *  3. No FIDO metadata-service class is named anywhere in OTS, and nothing calls
 *     `enableMetadataStatementSupport()`.
 *
 * Two and three are decision 0021's standing constraint rather than today's
 * state: eight of the library's ten historical advisories are in attestation-chain
 * and metadata code, which this configuration never enters, and switching either
 * on needs a new decision.
 */

$repoRoot = dirname(__DIR__, 3);

/**
 * Every PHP file OTS ships, as a path relative to the repository root.
 *
 * The skeleton's app and every package's source. Not `vendor/`, which is the
 * library itself, and not `tests/`, which may name whatever it is testing — a
 * test that could not name the library could not prove a ceremony verifies.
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

it('finds a source tree to scan', function () use ($sourceFiles, $repoRoot): void {
    // Without this the scans below could pass by reading no files at all.
    expect(count($sourceFiles($repoRoot)))->toBeGreaterThan(50);
});

it('lets exactly one class name the WebAuthn library', function () use ($sourceFiles, $matching, $repoRoot): void {
    // `use Webauthn\…` and `Webauthn\…::class`, which are the ways a file takes a
    // dependency on it. A mention in a comment is not one, and the comment in
    // every other file that explains the boundary must not trip the rule it
    // explains, which is why the pattern is anchored to those two forms.
    $named = $matching(
        $sourceFiles($repoRoot),
        '/(^\s*use\s+Webauthn\\\\[A-Za-z0-9_\\\\]+\s*(?:as\s+[A-Za-z0-9_]+\s*)?;)|(Webauthn\\\\[A-Za-z0-9_\\\\]+::class)/m',
        $repoRoot,
    );

    expect($named)->toBe(['packages/core/src/Identity/PasskeyCeremonies.php']);
});

it('finds the library in the one class that is allowed to name it', function () use ($matching, $repoRoot): void {
    // The probe for the scan above: it asserts on a one-item list, so without this
    // it could pass by matching nothing at all.
    expect($matching(
        ['packages/core/src/Identity/PasskeyCeremonies.php'],
        '/^\s*use\s+Webauthn\\\\/m',
        $repoRoot,
    ))->toBe(['packages/core/src/Identity/PasskeyCeremonies.php']);
});

it('names no attestation support but the none-only one', function () use ($sourceFiles, $matching, $repoRoot): void {
    // Verifying a real attestation needs a FIDO metadata service, a trust store
    // and a process for updating it, none of which any deliverable asks for.
    $named = $matching(
        $sourceFiles($repoRoot),
        '/\b(Packed|TPM|AndroidKey|Apple|FidoU2F|Compound)AttestationStatementSupport\b/',
        $repoRoot,
    );

    expect($named)->toBe([]);
});

it('names no metadata service anywhere, and enables none', function () use ($sourceFiles, $matching, $repoRoot): void {
    $named = $matching(
        $sourceFiles($repoRoot),
        '/(Webauthn\\\\MetadataService)|(enableMetadataStatementSupport)|(MetadataStatementRepository)'
        .'|(StatusReportRepository)|(CertificateChainValidator)/',
        $repoRoot,
    );

    expect($named)->toBe([]);
});

it('keeps the ceremony parameters decision 0021 fixed, in one place each', function (): void {
    // A deployment that could change these could lock every enrolled authenticator
    // on the platform out at once, so they are constants and not configuration.
    expect(PasskeyCeremonies::ATTESTATION)->toBe('none')
        ->and(PasskeyCeremonies::USER_VERIFICATION)->toBe('preferred')
        ->and(PasskeyCeremonies::RESIDENT_KEY)->toBe('discouraged');
});

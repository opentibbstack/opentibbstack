<?php

declare(strict_types=1);

namespace Tests\Isolation;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Finds every tenant model in the source tree, so one cannot arrive without an
 * isolation case (Phase 1 deliverable 9, task T7; AGENTS.md rule 9).
 *
 * Decision 0014 section 1 fixes where a tenant model lives:
 * `OpenTibbStack\Core\Models\Tenant\*` and
 * `OpenTibbStack\Modules\<Name>\Models\Tenant\*`. So the question "is there a
 * tenant model with no isolation case?" is answerable by looking at two
 * namespaces, and `tests/Feature/Isolation/TenantModelCoverageTest.php` asks it
 * on every run.
 *
 * ## A source scan, not reflection
 *
 * Classes are read out of the files rather than through the autoloader or
 * reflection, in the style of `tests/Architecture/MplHeaderTest.php` and
 * `tests/Architecture/BypassAllowlistTest.php`. That is what lets the fixture
 * that proves this detector live under an excluded fixture directory and never
 * be loaded or executed.
 *
 * ## Why it takes its roots as an argument
 *
 * There are no tenant models yet — Phase 2 brings the first — so a detector run
 * only against the real tree would pass for a whole task without anybody
 * knowing whether it can report anything at all. The roots are therefore a
 * parameter: the coverage test runs it against the real tree and expects
 * nothing missing, and against a fixture root holding one unregistered tenant
 * model and expects exactly that class back.
 */
final class TenantModelDiscovery
{
    /**
     * The directories tenant models live in, as decision 0014 fixes them.
     *
     * A module that does not exist yet contributes nothing, and a module added
     * later is picked up without this list changing, because the modules entry
     * is a glob over whatever is in `packages/modules`.
     *
     * App-side models are deliberately not scanned: decision 0014 section 1
     * puts published models in the core and module namespaces, and
     * `App\Tenant\*` is an optional convention for app code rather than a model
     * location.
     *
     * @return list<string>
     */
    public static function realRoots(): array
    {
        $repositoryRoot = dirname(__DIR__, 3);

        $roots = [$repositoryRoot.'/packages/core/src/Models/Tenant'];

        foreach (glob($repositoryRoot.'/packages/modules/*/src/Models/Tenant') ?: [] as $moduleRoot) {
            $roots[] = $moduleRoot;
        }

        return $roots;
    }

    /**
     * Every class declared under $roots, as a fully qualified name.
     *
     * @param  list<string>  $roots
     * @return list<string>
     */
    public static function discover(array $roots): array
    {
        $classes = [];

        foreach ($roots as $root) {
            if (! is_dir($root)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            );

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $classes[] = self::classIn($file->getPathname());
            }
        }

        sort($classes);

        return array_values(array_unique($classes));
    }

    /**
     * The tenant models that have no isolation case.
     *
     * @param  list<string>  $roots
     * @param  list<string>  $covered
     * @return list<string>
     */
    public static function missing(array $roots, array $covered): array
    {
        return array_values(array_diff(self::discover($roots), $covered));
    }

    /**
     * The entries in the covered list that no longer name a tenant model.
     *
     * Checked so the list cannot rot into coverage for a model somebody
     * deleted, which would otherwise read as proof that something is tested.
     *
     * @param  list<string>  $roots
     * @param  list<string>  $covered
     * @return list<string>
     */
    public static function stale(array $roots, array $covered): array
    {
        return array_values(array_diff($covered, self::discover($roots)));
    }

    /**
     * The fully qualified class name declared in one file.
     *
     * Deliberately strict: a file under a models directory that declares no
     * class, or more than one, is a mistake this detector must report rather
     * than skip, because a skipped file is a tenant model with no isolation
     * case.
     */
    private static function classIn(string $path): string
    {
        $source = (string) file_get_contents($path);

        preg_match('/^namespace\s+([^;]+);/m', $source, $namespaceMatch);
        preg_match_all('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $classMatches);

        $namespace = trim($namespaceMatch[1] ?? '');
        $names = $classMatches[1] ?? [];

        if ($namespace === '' || count($names) !== 1) {
            throw new RuntimeException(sprintf(
                'Cannot read a single class out of [%s]. A file under a tenant models directory must declare one '
                .'namespaced class, so that every tenant model can be matched against the isolation registry.',
                $path,
            ));
        }

        return $namespace.'\\'.$names[0];
    }
}

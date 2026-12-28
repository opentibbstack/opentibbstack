<?php

declare(strict_types=1);

// This file has no namespace, so the iterator classes below need no use
// statement. Importing a global class from the global namespace is a no-op and
// raises a PHP warning.

/**
 * Keeps core internals out of routes/, config/ and bootstrap/ (Phase 2 task T7,
 * closing the open item MASTERPLAN carries from the Phase 1 security review).
 *
 * MASTERPLAN states the gap and where it is closed: "Deptrac analyses classes
 * only and does not read the skeleton's `bootstrap/`, `config/`, `routes/` or
 * `database/`, so logic placed in a route closure or a config file can reach
 * `CoreInternal` and no checker objects … A test that fails the check command
 * when a file under `routes/` or `config/` names a `CoreInternal` class outside a
 * short reviewed list belongs with the Phase 2 deny-by-default route check."
 *
 * ## What a `CoreInternal` class is, read the same way Deptrac reads it
 *
 * Everything under `OpenTibbStack\Core\` **except** the published namespaces of
 * decision 0014 section 2: Contracts, Facades, Events, Enums, Exceptions, Casts,
 * Models\Concerns, Models\Landlord and Models\Tenant. The published model layers
 * matter here rather than in theory: `config/auth.php` names
 * `Models\Landlord\Identity` as the eloquent provider's model and
 * `config/multitenancy.php` names `Models\Landlord\Tenant`, and both are
 * published API an application is expected to name.
 *
 * The pattern is one expression, matching the Deptrac `CoreInternal` collector,
 * and the fixtures below prove both directions of it.
 *
 * ## Why a filesystem scan
 *
 * The same reason `BypassAllowlistTest`, `TenantMaintenanceAllowlistTest` and
 * `TestOnlyTenantRoleRowsTest` are filesystem scans: these files are
 * configuration and route definitions, not classes, so no class-graph checker
 * reads them. It needs no database and no booted application, and it fails on a
 * developer's machine for the same reason it fails in CI.
 *
 * ## What counts as naming a class
 *
 * A `use` statement, a `::class` constant, or a quoted fully-qualified name —
 * the three ways a configuration file can hand a class to the container. Prose
 * in a comment does not count, and that distinction is deliberate: four config
 * files explain their own behaviour by naming the core class that implements it
 * (`config/cache.php`, `config/database.php`, `config/ots.php`,
 * `config/session.php`), and a rule that could not tell an explanation from a
 * dependency would either fail on documentation or stop people writing it.
 */
$repoRoot = dirname(__DIR__, 3);
$skeleton = $repoRoot.'/skeleton';

/**
 * The reviewed list: file, the internal classes it may name, and why.
 *
 * Short on purpose. Two of the three entries are the ones MASTERPLAN says reach
 * `CoreInternal` "on purpose"; the third is the queue connection, which names the
 * driver class it configures.
 *
 * @var array<string, array<string, string>>
 */
$allowed = [
    'bootstrap/app.php' => [
        'OpenTibbStack\Core\Tenancy\ResolveTenant' => 'the global host rule (task T5)',
        'OpenTibbStack\Core\Tenancy\RequireTenant' => 'the tenant route middleware (task T5)',
        'OpenTibbStack\Core\Tenancy\CentralHosts' => 'the trusted host patterns (task T8)',
        'OpenTibbStack\Core\Tenancy\NeutralNotFound' => 'the one neutral answer (task T5)',
        'OpenTibbStack\Core\Access\PublicRoute' => 'an access declaration alias (task T7)',
        'OpenTibbStack\Core\Access\CentralRoute' => 'an access declaration alias (task T7)',
        'OpenTibbStack\Core\Access\PracticeRoute' => 'an access declaration alias (task T10)',
        'OpenTibbStack\Core\Access\RequirePermission' => 'an access declaration alias (task T7)',
        'OpenTibbStack\Core\Access\RouteDeclarationInvalid' => 'its render rule (task T7)',
        'OpenTibbStack\Core\Identity\SignInUnavailable' => 'its render rule (task T9)',
        'OpenTibbStack\Core\Identity\RequirePasskeys' => 'the passkey availability alias (task T13)',
        'OpenTibbStack\Core\Identity\EnforceSessionLifetime' => 'the session gate alias, and its slot in the middleware priority list (task T17)',
        'OpenTibbStack\Core\Identity\RequireRecentFactor' => 'the recent-factor alias, and its slot in the middleware priority list (task T17 PR B)',
        'OpenTibbStack\Core\Identity\ReAuthenticationUnavailable' => 'its render rule (task T17 PR B)',
        'OpenTibbStack\Core\Identity\LoginThrottled' => 'its render rule, which is the one answer every sign-in surface gives while a wait is in force (task T18)',
        'OpenTibbStack\Core\Identity\LoginLimitUnavailable' => 'its render rule, which fails an attempt that could not be counted closed as a 503 (task T18)',
    ],
    'config/multitenancy.php' => [
        'OpenTibbStack\Core\Tenancy\SubdomainTenantFinder' => 'the tenant finder (task T5)',
        'OpenTibbStack\Core\Tenancy\SwitchTenantDatabase' => 'a switch-tenant task (task T5b)',
        'OpenTibbStack\Core\Tenancy\SwitchTenantCache' => 'a switch-tenant task (task T8)',
        'OpenTibbStack\Core\Tenancy\SwitchTenantSession' => 'a switch-tenant task (task T8)',
        'OpenTibbStack\Core\Tenancy\SwitchTenantQueue' => 'a switch-tenant task (task T9)',
        'OpenTibbStack\Core\Queue\MakeQueueTenantAware' => 'the job middleware (task T9)',
    ],
    'config/queue.php' => [
        'OpenTibbStack\Core\Queue\OtsRedisQueue' => 'the queue driver it configures (task T9)',
        'OpenTibbStack\Core\Tenancy\TenantQueue' => 'the central queue name (task T9)',
    ],
];

/**
 * The published namespaces of decision 0014 section 2, as one alternation.
 *
 * `Models\Concerns`, `Models\Landlord` and `Models\Tenant` are published; every
 * other `Models\…` is not, which is why the model group is spelt out rather than
 * matched as `Models\\`.
 */
$published = 'Contracts|Facades|Events|Enums|Exceptions|Casts|Models\\\\(Landlord|Tenant|Concerns)';

/**
 * Every internal class a file names, in the three forms that hand a class to the
 * container. Prose in a comment is not one of them.
 *
 * @return list<string>
 */
$internalClassesIn = static function (string $contents) use ($published): array {
    $patterns = [
        // use OpenTibbStack\Core\X\Y;
        '/^\s*use\s+(OpenTibbStack\\\\Core\\\\[A-Za-z0-9_\\\\]+)\s*(?:as\s+[A-Za-z0-9_]+\s*)?;/m',
        // OpenTibbStack\Core\X\Y::class
        '/(OpenTibbStack\\\\Core\\\\[A-Za-z0-9_\\\\]+)::class/',
        // 'OpenTibbStack\Core\X\Y' or "OpenTibbStack\\Core\\X\\Y"
        '/[\'"]\\\\?(OpenTibbStack(?:\\\\\\\\|\\\\)Core(?:(?:\\\\\\\\|\\\\)[A-Za-z0-9_]+)+)[\'"]/',
    ];

    $found = [];

    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $contents, $matches) === false) {
            continue;
        }

        foreach ($matches[1] as $class) {
            $class = str_replace('\\\\', '\\', $class);

            // Published surface is reachable by design: an application names a
            // contract, an enum, an exception, a cast or a model (decision 0014
            // section 2).
            if (preg_match('/^OpenTibbStack\\\\Core\\\\('.$published.')\\\\/', $class) === 1) {
                continue;
            }

            if (! in_array($class, $found, true)) {
                $found[] = $class;
            }
        }
    }

    sort($found);

    return $found;
};

/**
 * Every PHP file under the scanned folders, relative to the skeleton.
 *
 * `bootstrap/cache` is skipped: it holds generated files, it is not committed as
 * source, and a cached provider list names every provider there is.
 *
 * @return list<string>
 */
$scannedFiles = (static function (string $skeleton): array {
    $roots = ['routes', 'config', 'bootstrap'];

    $files = [];

    foreach ($roots as $root) {
        $directory = $skeleton.'/'.$root;

        if (! is_dir($directory)) {
            continue;
        }

        $directories = new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS);

        $filtered = new RecursiveCallbackFilterIterator(
            $directories,
            static fn (SplFileInfo $file): bool => ! $file->isDir() || $file->getFilename() !== 'cache',
        );

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($filtered) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $path = str_replace('\\', '/', $file->getPathname());
                $files[] = substr($path, strlen(str_replace('\\', '/', $skeleton)) + 1);
            }
        }
    }

    sort($files);

    return $files;
})($skeleton);

it('finds the route and configuration files to scan', function () use ($scannedFiles): void {
    // Without this the scan below could pass by finding no files at all.
    expect(count($scannedFiles))->toBeGreaterThan(10)
        ->and($scannedFiles)->toContain('routes/web.php')
        ->and($scannedFiles)->toContain('config/multitenancy.php')
        ->and($scannedFiles)->toContain('bootstrap/app.php');
});

it('names no core internal class outside the reviewed list', function () use ($scannedFiles, $skeleton, $allowed, $internalClassesIn): void {
    $offenders = [];

    foreach ($scannedFiles as $file) {
        $contents = file_get_contents($skeleton.'/'.$file);

        if ($contents === false) {
            continue;
        }

        foreach ($internalClassesIn($contents) as $class) {
            if (! isset($allowed[$file][$class])) {
                $offenders[] = $file.': '.$class;
            }
        }
    }

    // To add an entry: say in the list above which file names it and why, which
    // is the review this test exists to force. If the class is something an
    // application should be able to name, the answer is to publish it through a
    // contract (decision 0014 section 2), not to grow this list.
    expect($offenders)->toBe([]);
});

it('keeps the reviewed list down to the files that really name one', function () use ($skeleton, $allowed, $internalClassesIn): void {
    // The pin cannot rot the other way either: an entry for a class a file no
    // longer names is a permission nobody needs, left standing.
    $stale = [];

    foreach ($allowed as $file => $classes) {
        $contents = file_get_contents($skeleton.'/'.$file);

        $named = $contents === false ? [] : $internalClassesIn($contents);

        foreach (array_keys($classes) as $class) {
            if (! in_array($class, $named, true)) {
                $stale[] = $file.': '.$class;
            }
        }
    }

    expect($stale)->toBe([]);
});

it('reads a class named in each of the three forms', function (string $source) use ($internalClassesIn): void {
    expect($internalClassesIn($source))->toBe(['OpenTibbStack\Core\Tenancy\ResolveTenant']);
})->with([
    'a use statement' => ["<?php\nuse OpenTibbStack\\Core\\Tenancy\\ResolveTenant;"],
    'an aliased use statement' => ["<?php\nuse OpenTibbStack\\Core\\Tenancy\\ResolveTenant as Host;"],
    'a class constant' => ['<?php return [OpenTibbStack\Core\Tenancy\ResolveTenant::class];'],
    'a single-quoted name' => ["<?php return ['OpenTibbStack\\Core\\Tenancy\\ResolveTenant'];"],
    'a double-quoted escaped name' => ['<?php return ["OpenTibbStack\\\\Core\\\\Tenancy\\\\ResolveTenant"];'],
    'a leading-backslash name' => ["<?php return ['\\OpenTibbStack\\Core\\Tenancy\\ResolveTenant'];"],
]);

it('reads prose in a comment as prose', function (string $source) use ($internalClassesIn): void {
    // The four config files that explain themselves by naming a core class do it
    // in exactly these shapes.
    expect($internalClassesIn($source))->toBe([]);
})->with([
    'a line comment' => ['<?php // OpenTibbStack\Core\Tenancy\SwitchTenantCache moves this prefix.'],
    'a block comment' => ["<?php\n/*\n * See OpenTibbStack\\Core\\Console\\MigrationLock.\n */\nreturn [];"],
    'a docblock' => ["<?php\n/**\n * Validated by OpenTibbStack\\Core\\Database\\TenantAccountHost.\n */\nreturn [];"],
]);

it('allows every published namespace, and only those', function (string $class, bool $allowedHere) use ($internalClassesIn): void {
    $found = $internalClassesIn("<?php\nuse ".$class.';');

    expect($found)->toBe($allowedHere ? [] : [$class]);
})->with([
    // Published (decision 0014 section 2): an application is expected to name
    // these, and two config files already do.
    'a landlord model' => ['OpenTibbStack\Core\Models\Landlord\Identity', true],
    'a tenant model' => ['OpenTibbStack\Core\Models\Tenant\Role', true],
    'a contract' => ['OpenTibbStack\Core\Contracts\PermissionRegistry', true],
    'an enum' => ['OpenTibbStack\Core\Enums\TenantState', true],
    'an exception' => ['OpenTibbStack\Core\Exceptions\AccessDenied', true],
    'a cast' => ['OpenTibbStack\Core\Casts\EncryptedText', true],
    'a model concern' => ['OpenTibbStack\Core\Models\Concerns\Example', true],
    // Internal: the whole point of the rule.
    'a tenancy class' => ['OpenTibbStack\Core\Tenancy\CreateTenant', false],
    'an access class' => ['OpenTibbStack\Core\Access\TenantPermissions', false],
    'a database class' => ['OpenTibbStack\Core\Database\StatementPolicy', false],
    'a console class' => ['OpenTibbStack\Core\Console\MigrationLock', false],
    'the service provider' => ['OpenTibbStack\Core\CoreServiceProvider', false],
]);

it('ignores classes from outside core', function () use ($internalClassesIn): void {
    expect($internalClassesIn("<?php\nuse Illuminate\\Support\\Facades\\Route;\nuse Spatie\\Multitenancy\\Models\\Tenant;"))
        ->toBe([]);
});

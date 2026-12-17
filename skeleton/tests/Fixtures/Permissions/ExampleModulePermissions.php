<?php

declare(strict_types=1);

namespace Tests\Fixtures\Permissions;

use OpenTibbStack\Core\Contracts\Permission;
use OpenTibbStack\Core\Contracts\ProvidesPermissions;

/**
 * A module's permission provider, for the registry tests (Phase 2 deliverable 9,
 * task T3).
 *
 * It stands in for what a real module will ship from Phase 6, and it reaches the
 * registry through nothing but the published contracts: `ProvidesPermissions`,
 * `Permission` and `PermissionRegistry`. No core file is edited to make this
 * work, which is the thing the feature test is there to prove.
 *
 * ## Why it lives here and not under packages/modules
 *
 * Decision 0014 section 6: "packages/ carries no placeholder classes: nothing
 * lands there until a phase needs it." The first module is Phase 6 deliverable
 * 7, and `packages/modules` only joins the PHPStan paths when it arrives
 * (Phase 6 deliverable 8).
 *
 * ## Why its namespace is not OpenTibbStack\Modules\Example
 *
 * The registry's behaviour does not depend on where a provider's class sits: a
 * provider is identified by its owner() and by the catalogue having constructed
 * core's own, never by a namespace. A fake class under the real module namespace
 * would need a Composer classmap entry and would be seen by Deptrac, which
 * already scans ../packages/modules, for no gain in what is being proved.
 *
 * The owner is deliberately `example-module` rather than `core`: a provider
 * claiming `core` is refused, and `PermissionRegistryTest` proves that with its
 * own provider.
 */
final class ExampleModulePermissions implements ProvidesPermissions
{
    public const string OWNER = 'example-module';

    public function owner(): string
    {
        return self::OWNER;
    }

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return [
            Permission::named('example-module.widgets.view', 'See this practice\'s widgets.'),
            Permission::named('example-module.widgets.manage', 'Create and change this practice\'s widgets.'),
        ];
    }
}

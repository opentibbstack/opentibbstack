<?php

declare(strict_types=1);

use OpenTibbStack\Core\Access\CorePermissions;
use OpenTibbStack\Core\Access\PermissionCatalogue;
use OpenTibbStack\Core\Contracts\Permission;
use OpenTibbStack\Core\Contracts\PermissionRegistry;
use OpenTibbStack\Core\Contracts\ProvidesPermissions;
use OpenTibbStack\Core\Exceptions\PermissionOwnerMismatch;
use Tests\Fixtures\Permissions\ExampleModulePermissions;

/*
 * The registry as the application sees it (Phase 2 deliverable 9, task T3).
 *
 * The unit tests cover the catalogue's behaviour. What is proved here is the
 * wiring: one singleton behind the published contract, core's permissions
 * present after boot, nothing having read the registry during boot, and a module
 * adding its own permissions through published surface with no core file edited.
 *
 * No database is touched. The registry holds no rows, no cache and no tenant.
 */

it('binds one registry behind the published contract', function (): void {
    expect(app(PermissionRegistry::class))->toBeInstanceOf(PermissionCatalogue::class)
        ->and(app(PermissionRegistry::class))->toBe(app(PermissionRegistry::class))
        ->and(app(PermissionRegistry::class))->toBe(app(PermissionCatalogue::class));
});

it('holds core\'s four permissions after boot', function (): void {
    $registry = app(PermissionRegistry::class);

    expect(array_map(
        static fn (Permission $permission): string => $permission->name,
        $registry->all(),
    ))->toBe([
        'core.memberships.manage',
        'core.memberships.view',
        'core.roles.manage',
        'core.roles.view',
    ]);
});

it('boots without reading the registry, so a module can still register', function (): void {
    // Sealing is what makes this worth asserting: if anything in core's boot
    // read the registry, no module could ever add to it.
    $registry = app(PermissionRegistry::class);

    $registry->register(new ExampleModulePermissions);

    expect($registry->has('example-module.widgets.view'))->toBeTrue();
});

it('takes a module\'s permissions through nothing but published contracts', function (): void {
    $registry = app(PermissionRegistry::class);

    $registry->register(new ExampleModulePermissions);

    expect($registry->has('example-module.widgets.view'))->toBeTrue()
        ->and($registry->has('example-module.widgets.manage'))->toBeTrue()
        ->and($registry->get('example-module.widgets.view')->owner())->toBe('example-module')
        ->and($registry->groups())->toBe([
            'core.memberships',
            'core.roles',
            'example-module.widgets',
        ])
        ->and(array_map(
            static fn (Permission $permission): string => $permission->name,
            $registry->inGroup('example-module.widgets'),
        ))->toBe(['example-module.widgets.manage', 'example-module.widgets.view']);
});

it('refuses a module that claims the framework\'s owner', function (): void {
    // The string is the one core's own provider returns. The catalogue knows
    // its own provider by having constructed it, so copying the string gains
    // a module nothing.
    $registry = app(PermissionRegistry::class);

    $impostor = new class implements ProvidesPermissions
    {
        public function owner(): string
        {
            return CorePermissions::OWNER;
        }

        public function permissions(): array
        {
            return [Permission::named('core.roles.destroy', 'Delete a built-in role.')];
        }
    };

    expect(fn () => $registry->register($impostor))
        ->toThrow(function (PermissionOwnerMismatch $mismatch): void {
            expect($mismatch->owner)->toBe('core')
                ->and($mismatch->permission)->toBeNull();
        });
});

it('refuses a module that declares a name under another module\'s prefix', function (): void {
    $registry = app(PermissionRegistry::class);

    $trespasser = new class implements ProvidesPermissions
    {
        public function owner(): string
        {
            return 'example-module';
        }

        public function permissions(): array
        {
            return [Permission::named('storage.files.download', 'Download a file.')];
        }
    };

    expect(fn () => $registry->register($trespasser))
        ->toThrow(function (PermissionOwnerMismatch $mismatch): void {
            expect($mismatch->permission)->toBe('storage.files.download')
                ->and($mismatch->owner)->toBe('example-module');
        });
});

it('grants nothing and checks nobody', function (): void {
    // Task T3 ships the registry alone: no role holds any of these until task
    // T5 seeds the built-in roles, and nothing checks them until task T7 wires
    // the gate. The contract's own surface is the assertion.
    $methods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(PermissionRegistry::class))->getMethods(),
    );

    sort($methods);

    expect($methods)->toBe(['all', 'get', 'groups', 'has', 'inGroup', 'register']);
});

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Access\PermissionCatalogue;
use OpenTibbStack\Core\Contracts\Permission;
use OpenTibbStack\Core\Contracts\ProvidesPermissions;
use OpenTibbStack\Core\Exceptions\DuplicatePermission;
use OpenTibbStack\Core\Exceptions\PermissionNameRefused;
use OpenTibbStack\Core\Exceptions\PermissionOwnerMismatch;
use OpenTibbStack\Core\Exceptions\PermissionRegistrySealed;
use OpenTibbStack\Core\Exceptions\UnknownPermission;

/*
 * The registry (Phase 2 deliverable 9, task T3).
 *
 * No database, no cache, no container and no tenant: the set is a property of
 * the installed code (decision 0018), so every case here is pure. A test in
 * this file that needed a connection would be the signal that the registry had
 * grown state it must not hold.
 */

/**
 * A provider standing in for a module.
 *
 * @param  list<string>  $names
 */
function permissionProviderFor(string $owner, array $names): ProvidesPermissions
{
    return new class($owner, $names) implements ProvidesPermissions
    {
        /**
         * @param  list<string>  $names
         */
        public function __construct(
            private readonly string $ownerSegment,
            private readonly array $names,
        ) {}

        public function owner(): string
        {
            return $this->ownerSegment;
        }

        public function permissions(): array
        {
            return array_map(
                static fn (string $name): Permission => Permission::named($name, 'A description.'),
                $this->names,
            );
        }
    };
}

it('holds core\'s own permissions from the moment it is built', function (): void {
    // Core's provider is the one the catalogue constructs: nothing registered
    // it, and nothing could have registered it under that owner.
    $catalogue = new PermissionCatalogue;

    expect($catalogue->has('core.roles.view'))->toBeTrue()
        ->and($catalogue->has('core.roles.manage'))->toBeTrue()
        ->and($catalogue->has('core.memberships.view'))->toBeTrue()
        ->and($catalogue->has('core.memberships.manage'))->toBeTrue();
});

it('answers false for a name it does not hold, and never throws', function (string $name): void {
    // The fail-closed half. The gate calls this on every request, so a throw
    // here would invite a catch that swallows into an allow.
    expect((new PermissionCatalogue)->has($name))->toBeFalse();
})->with([
    'an absent name' => 'core.roles.destroy',
    'an absent owner' => 'patient-index.patients.export',
    'empty' => '',
    'one segment' => 'core',
    'capitalised' => 'CORE.ROLES.VIEW',
    'padded' => ' core.roles.view ',
    'an underscore' => 'core.roles_view',
    'markup' => '<script>alert(1)</script>',
    'a null byte' => "core.roles.\0view",
    'four kilobytes' => [str_repeat('a', 4096)],
]);

it('hands back the permission a name holds', function (): void {
    $permission = (new PermissionCatalogue)->get('core.memberships.manage');

    expect($permission->name)->toBe('core.memberships.manage')
        ->and($permission->group())->toBe('core.memberships')
        ->and($permission->owner())->toBe('core')
        ->and($permission->description)->not->toBeEmpty();
});

it('throws on get for a name it does not hold, naming none of it', function (string $name): void {
    expect(fn (): Permission => (new PermissionCatalogue)->get($name))
        ->toThrow(function (UnknownPermission $unknown) use ($name): void {
            expect($unknown->getMessage())->not->toContain($name)
                ->and(preg_match('/\A[a-z0-9.?-]*\z/D', $unknown->sanitizedName()))->toBe(1);
        });
})->with([
    'an absent name' => 'core.roles.destroy',
    'one segment' => 'core',
    'markup' => '<script>alert(1)</script>',
    'a forged log line' => "core.roles.view\nFAKE LOG LINE",
]);

it('lists everything sorted by name', function (): void {
    expect(array_map(
        static fn (Permission $permission): string => $permission->name,
        (new PermissionCatalogue)->all(),
    ))->toBe([
        'core.memberships.manage',
        'core.memberships.view',
        'core.roles.manage',
        'core.roles.view',
    ]);
});

it('lists the same order whichever order the providers came in', function (): void {
    // Determinism is what lets a screen, a test and the task T7 static check
    // agree, and it is why a provider's own ordering carries nothing.
    $first = new PermissionCatalogue;
    $first->register(permissionProviderFor('alpha', ['alpha.things.view']));
    $first->register(permissionProviderFor('zulu', ['zulu.things.view']));

    $second = new PermissionCatalogue;
    $second->register(permissionProviderFor('zulu', ['zulu.things.view']));
    $second->register(permissionProviderFor('alpha', ['alpha.things.view']));

    $names = static fn (PermissionCatalogue $catalogue): array => array_map(
        static fn (Permission $permission): string => $permission->name,
        $catalogue->all(),
    );

    expect($names($first))->toBe($names($second))
        ->and($names($first))->toBe([
            'alpha.things.view',
            'core.memberships.manage',
            'core.memberships.view',
            'core.roles.manage',
            'core.roles.view',
            'zulu.things.view',
        ]);
});

it('lists one group, sorted, and nothing from another', function (): void {
    expect(array_map(
        static fn (Permission $permission): string => $permission->name,
        (new PermissionCatalogue)->inGroup('core.roles'),
    ))->toBe(['core.roles.manage', 'core.roles.view']);
});

it('gives an empty list for a group it does not hold', function (string $group): void {
    // A screen listing a group a disabled module owns shows nothing, which is
    // what Phase 6 wants, rather than failing the page.
    expect((new PermissionCatalogue)->inGroup($group))->toBe([]);
})->with([
    'an absent group' => 'core.settings',
    'an absent owner' => 'patient-index.patients',
    'a whole name' => 'core.roles.view',
    'one segment' => 'core',
    'empty' => '',
    'markup' => '<script>alert(1)</script>',
]);

it('lists its groups, sorted and deduplicated', function (): void {
    expect((new PermissionCatalogue)->groups())->toBe(['core.memberships', 'core.roles']);
});

it('takes a module\'s permissions under the module\'s own owner', function (): void {
    $catalogue = new PermissionCatalogue;

    $catalogue->register(permissionProviderFor('patient-index', [
        'patient-index.patients.view',
        'patient-index.patients.export',
    ]));

    expect($catalogue->has('patient-index.patients.view'))->toBeTrue()
        ->and($catalogue->has('patient-index.patients.export'))->toBeTrue()
        ->and($catalogue->has('core.roles.view'))->toBeTrue()
        ->and($catalogue->groups())->toBe(['core.memberships', 'core.roles', 'patient-index.patients'])
        ->and(array_map(
            static fn (Permission $permission): string => $permission->name,
            $catalogue->inGroup('patient-index.patients'),
        ))->toBe(['patient-index.patients.export', 'patient-index.patients.view']);
});

it('takes a provider that offers nothing', function (): void {
    $catalogue = new PermissionCatalogue;

    $catalogue->register(permissionProviderFor('patient-index', []));

    expect($catalogue->all())->toHaveCount(4)
        ->and($catalogue->has('core.roles.view'))->toBeTrue();
});

it('refuses a provider that claims the reserved owner core', function (): void {
    // Identity is which object the catalogue constructed, never the string: this
    // provider returns exactly what core's own provider returns.
    $catalogue = new PermissionCatalogue;

    expect(fn () => $catalogue->register(permissionProviderFor('core', ['core.roles.destroy'])))
        ->toThrow(function (PermissionOwnerMismatch $mismatch): void {
            expect($mismatch->owner)->toBe('core')
                ->and($mismatch->permission)->toBeNull();
        });
});

it('refuses a provider that declares a name under another owner', function (string $owner, string $name): void {
    $catalogue = new PermissionCatalogue;

    expect(fn () => $catalogue->register(permissionProviderFor($owner, [$name])))
        ->toThrow(function (PermissionOwnerMismatch $mismatch) use ($owner, $name): void {
            expect($mismatch->owner)->toBe($owner)
                ->and($mismatch->permission)->toBe($name);
        });
})->with([
    'core\'s prefix' => ['patient-index', 'core.roles.destroy'],
    'another module\'s prefix' => ['patient-index', 'storage.files.download'],
    'a near miss' => ['patient-index', 'patient-indexes.patients.view'],
]);

it('refuses a provider whose owner is not a legal segment', function (string $owner): void {
    $catalogue = new PermissionCatalogue;

    expect(fn () => $catalogue->register(permissionProviderFor($owner, [])))
        ->toThrow(PermissionNameRefused::class);
})->with([
    'empty' => '',
    'dotted' => 'patient.index',
    'capitalised' => 'PatientIndex',
    'an underscore' => 'patient_index',
    'padded' => ' patient-index ',
    'a leading digit' => '2patient',
    'a trailing hyphen' => 'patient-',
    'two hyphens in a row' => 'patient--index',
    '41 bytes' => [str_repeat('a', 41)],
]);

it('refuses a name another provider already registered', function (): void {
    $catalogue = new PermissionCatalogue;
    $catalogue->register(permissionProviderFor('patient-index', ['patient-index.patients.view']));

    // A second provider cannot return the first one's owner either, so the only
    // way two providers collide is a provider registered twice.
    expect(fn () => $catalogue->register(permissionProviderFor('patient-index', ['patient-index.patients.view'])))
        ->toThrow(function (DuplicatePermission $duplicate): void {
            expect($duplicate->permission)->toBe('patient-index.patients.view');
        });
});

it('refuses a provider that declares one name twice', function (): void {
    $catalogue = new PermissionCatalogue;

    expect(fn () => $catalogue->register(permissionProviderFor('patient-index', [
        'patient-index.patients.view',
        'patient-index.patients.view',
    ])))->toThrow(DuplicatePermission::class);
});

it('is left unusable by a refusal, rather than half-built', function (Closure $refuse): void {
    // Half a module's permissions is a permission set nobody reviewed, so every
    // later call rethrows the refusal rather than answering from a partial set.
    $catalogue = new PermissionCatalogue;

    $thrown = null;

    try {
        $refuse($catalogue);
    } catch (RuntimeException $refusal) {
        $thrown = $refusal;
    }

    expect($thrown)->not->toBeNull()
        ->and(fn (): bool => $catalogue->has('core.roles.view'))->toThrow($thrown)
        ->and(fn (): Permission => $catalogue->get('core.roles.view'))->toThrow($thrown)
        ->and(fn (): array => $catalogue->all())->toThrow($thrown)
        ->and(fn (): array => $catalogue->inGroup('core.roles'))->toThrow($thrown)
        ->and(fn (): array => $catalogue->groups())->toThrow($thrown)
        ->and(fn () => $catalogue->register(permissionProviderFor('storage', ['storage.files.view'])))
        ->toThrow($thrown);
})->with([
    'the reserved owner' => [fn (PermissionCatalogue $catalogue) => $catalogue->register(
        permissionProviderFor('core', []),
    )],
    'a name under another owner' => [fn (PermissionCatalogue $catalogue) => $catalogue->register(
        permissionProviderFor('patient-index', ['core.roles.destroy']),
    )],
    'an illegal owner' => [fn (PermissionCatalogue $catalogue) => $catalogue->register(
        permissionProviderFor('Patient_Index', []),
    )],
    'a duplicate name' => [fn (PermissionCatalogue $catalogue) => $catalogue->register(
        permissionProviderFor('patient-index', ['patient-index.patients.view', 'patient-index.patients.view']),
    )],
]);

it('keeps a partly refused provider\'s earlier names out of a fresh registry', function (): void {
    // Nothing is committed until a provider has passed every check, so the
    // first of these two names is never visible anywhere.
    $catalogue = new PermissionCatalogue;

    try {
        $catalogue->register(permissionProviderFor('patient-index', [
            'patient-index.patients.view',
            'core.roles.destroy',
        ]));
    } catch (PermissionOwnerMismatch) {
        // The refusal itself is asserted above; what matters here is the state.
    }

    expect(fn (): bool => $catalogue->has('patient-index.patients.view'))
        ->toThrow(PermissionOwnerMismatch::class)
        ->and((new PermissionCatalogue)->has('patient-index.patients.view'))->toBeFalse();
});

it('seals itself on the first read and refuses a later registration', function (string $read): void {
    $catalogue = new PermissionCatalogue;

    match ($read) {
        'has' => $catalogue->has('core.roles.view'),
        'all' => $catalogue->all(),
        'groups' => $catalogue->groups(),
        'inGroup' => $catalogue->inGroup('core.roles'),
        default => $catalogue->get('core.roles.view'),
    };

    expect(fn () => $catalogue->register(permissionProviderFor('patient-index', ['patient-index.patients.view'])))
        ->toThrow(PermissionRegistrySealed::class);
})->with(['has', 'get', 'all', 'groups', 'inGroup']);

it('stays usable after a sealed registration is refused', function (): void {
    // A late registration is refused; a working application does not go down
    // because of one. That is the difference between sealed and unusable.
    $catalogue = new PermissionCatalogue;
    $catalogue->all();

    try {
        $catalogue->register(permissionProviderFor('patient-index', ['patient-index.patients.view']));
    } catch (PermissionRegistrySealed) {
        // Expected; the point is what follows.
    }

    expect($catalogue->has('core.roles.view'))->toBeTrue()
        ->and($catalogue->has('patient-index.patients.view'))->toBeFalse()
        ->and($catalogue->all())->toHaveCount(4);
});

it('names no database, cache, tenant or request anywhere in its source', function (): void {
    // Rule 5 and rule 8 are not at risk here because there is nothing to scope:
    // this asserts that stays true, since a connection or a cache key appearing
    // in the registry is the first step towards a per-tenant answer from a
    // set that is supposed to be a property of the installed code.
    $source = (string) file_get_contents(
        (string) (new ReflectionClass(PermissionCatalogue::class))->getFileName(),
    );

    foreach (['DB::', 'Cache::', 'Eloquent', 'connection(', 'tenant(', 'request('] as $forbidden) {
        expect($source)->not->toContain($forbidden);
    }
});

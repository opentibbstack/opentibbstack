<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Analysis\Support;

/**
 * The namespace facts from decision 0014, in one place.
 *
 * Both custom rules in this directory read package boundaries and model sides
 * off the class namespace, because that is all the layer map has to work with
 * and all a module author has to get right.
 */
final class PackageSurface
{
    /**
     * The published surface of a package, relative to the package namespace.
     *
     * Casts and Models\Concerns are public because a model outside the package
     * cannot be built without them: the encrypted casts, the audit trait and
     * the tenant scope all live there.
     *
     * @var list<string>
     */
    public const PUBLIC_PREFIXES = [
        'Contracts\\',
        'Facades\\',
        'Events\\',
        'Enums\\',
        'Exceptions\\',
        'Casts\\',
        'Models\\Concerns\\',
        'Models\\Landlord\\',
        'Models\\Tenant\\',
    ];

    /**
     * The one namespace exempt from the landlord and tenant mixing rule: the
     * code that resolves and switches tenants has to hold a landlord tenant
     * record and a tenant model in the same class.
     */
    public const TENANCY_NAMESPACE = 'OpenTibbStack\\Core\\Tenancy\\';

    private const MODULE_PATTERN = '~^OpenTibbStack\\\\Modules\\\\([A-Za-z0-9]+)\\\\~';

    private const LANDLORD_MODEL_PATTERN = '~(?:\\\\Models\\\\Landlord\\\\|^App\\\\Landlord\\\\Models\\\\)~';

    private const TENANT_MODEL_PATTERN = '~(?:\\\\Models\\\\Tenant\\\\|^App\\\\Tenant\\\\Models\\\\)~';

    /**
     * The module a class belongs to, or null when it is not module code.
     */
    public static function module(string $class): ?string
    {
        if (preg_match(self::MODULE_PATTERN, $class, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * Is this class part of the named module's published surface?
     */
    public static function isPublicInModule(string $class, string $module): bool
    {
        $prefix = 'OpenTibbStack\\Modules\\'.$module.'\\';

        if (! str_starts_with($class, $prefix)) {
            return false;
        }

        $relative = substr($class, strlen($prefix));

        foreach (self::PUBLIC_PREFIXES as $publicPrefix) {
            if (str_starts_with($relative, $publicPrefix)) {
                return true;
            }
        }

        return false;
    }

    public static function isLandlordModel(string $class): bool
    {
        return preg_match(self::LANDLORD_MODEL_PATTERN, $class) === 1;
    }

    public static function isTenantModel(string $class): bool
    {
        return preg_match(self::TENANT_MODEL_PATTERN, $class) === 1;
    }

    public static function isTenancyCode(string $class): bool
    {
        return str_starts_with($class, self::TENANCY_NAMESPACE);
    }
}

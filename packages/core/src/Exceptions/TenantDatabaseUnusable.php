<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use RuntimeException;

/**
 * Thrown when the tenant database connection cannot be pointed at a tenant, or
 * is reached while it is still the fail-closed template (Phase 1 deliverable 5,
 * task T5b).
 *
 * Every one of these is a refusal, never a fallback. A tenant row that does not
 * carry a usable database name, MySQL user and password is a broken tenant, and
 * the only safe answer is to stop: falling back to the landlord connection
 * would run tenant queries against the central database, and falling back to
 * whatever the driver picked would run them against another practice's records.
 * Both are silent, and both are the failure decision 0003 exists to prevent.
 *
 * ## What these messages carry, and what they must not
 *
 * The column name, the tenant's `id`, and nothing else.
 *
 * Not the value. A refused database name or MySQL user is an identifier that
 * failed a shape check, so it is a string of unknown provenance, and the
 * password is a credential that may never reach a log or an exception message
 * (AGENTS.md rules 11 and 12). Not the tenant's name either: decision 0015
 * classifies `tenants.name` as encrypted data, and a tenant is identified by
 * `id` or `subdomain` in anything a human or a log file reads.
 *
 * Published surface: application code catches this (decision 0014 section 2).
 */
final class TenantDatabaseUnusable extends RuntimeException
{
    /**
     * A per-tenant value the connection cannot be built without is missing or
     * blank on the tenant row.
     */
    public static function missingValue(string $column, string|int $tenantId): self
    {
        return new self(sprintf(
            'The [%s] column of tenant [%s] is missing or blank, so the tenant database connection cannot be '
            .'built. The connection fails closed: it is never pointed at the landlord database and never left '
            .'pointing at another tenant (decision 0003).',
            $column,
            $tenantId,
        ));
    }

    /**
     * A per-tenant identifier on the tenant row is not of a shape that is safe
     * to put into a connection.
     *
     * The value is deliberately absent from the message: it failed a shape
     * check, so it is a string of unknown provenance.
     */
    public static function malformedIdentifier(string $column, string|int $tenantId, string $allowed): self
    {
        return new self(sprintf(
            'The [%s] column of tenant [%s] is not a usable identifier. It has to match %s. The value is not '
            .'repeated here on purpose. The connection fails closed rather than passing an identifier of '
            .'unknown shape to the driver.',
            $column,
            $tenantId,
            $allowed,
        ));
    }

    /**
     * The tenant handed to the switch-tenant task is not the OTS landlord
     * model.
     *
     * Spatie's `IsTenant` promises a database name and nothing more. The MySQL
     * user and its password live on the OTS model, with the password behind its
     * cast, so any other model would hand this task the encrypted password as
     * if it were the password. `TenancyServiceProvider` refuses to boot on a
     * model that is not the OTS one, so reaching this means a tenant was built
     * past the configuration.
     */
    public static function notAnOtsTenant(string $class): self
    {
        return new self(sprintf(
            'Tenant class [%s] is not the OTS landlord tenant model, so it carries no MySQL user and no '
            .'password for its database. The tenant database connection is not switched (decision 0003).',
            $class,
        ));
    }

    /**
     * The tenant connection was reached while it was still the template.
     *
     * This is the refusal the connection template in `config/database.php` is
     * built around: it names no database and carries no credentials, so there
     * is nothing to fall back to, and the failure has to be this exception
     * rather than a connection attempt that happens to fail in the driver.
     */
    public static function noCurrentTenant(string $column): self
    {
        return new self(sprintf(
            'The tenant database connection was reached with no current tenant: it still holds no [%s]. A '
            .'tenant is made current first, which is what fills the connection from that tenant\'s own row '
            .'(decision 0003, AGENTS.md rule 5).',
            $column,
        ));
    }
}

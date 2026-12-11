<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when the landlord database cannot be asked which tenant a subdomain
 * belongs to (Phase 1 deliverable 2, task T5).
 *
 * This exists so that an outage is never answered with the neutral not-found
 * page. "This address does not exist" and "we cannot tell you right now" are
 * different statements: the first one, served while the central database is
 * down, tells every practice in the platform that it has been deleted, and
 * tells an operator watching the status page that nothing is wrong.
 *
 * The request therefore fails closed with a 503 and its own neutral page, and
 * the exception is reported through the ordinary exception handler so the
 * outage reaches the log.
 *
 * The message carries no part of the host and no part of the subdomain. A Host
 * header is untrusted input (AGENTS.md rule 11), and this message reaches the
 * log on every request for as long as the outage lasts, so a host in it would
 * be an attacker-controlled string repeated into the log at whatever rate the
 * attacker chooses.
 *
 * Neither does the chain under it. Task T12b stopped the finder attaching the
 * driver's exception: a `QueryException` on the lookup carries the subdomain,
 * because it is the query's one binding, and every database exception carries
 * the host, the port and the database name whatever the connection's
 * binding-masking setting says. What is attached instead is the SQLSTATE and
 * the driver's error number, which is what tells a refused connection from a
 * timeout from rejected credentials — see
 * `OpenTibbStack\Core\Database\DriverDiagnosis`. A caller that passes its own
 * previous exception is responsible for what that one carries.
 *
 * Published surface: application code catches this (decision 0014 section 2).
 */
final class TenantLookupUnavailable extends RuntimeException
{
    public static function whileResolvingSubdomain(?Throwable $previous = null): self
    {
        return new self(
            'The landlord database could not be reached while resolving the tenant for this request. The '
            .'request fails closed: a tenant is never guessed, and a database outage is never reported as an '
            .'unknown address (decision 0003).',
            previous: $previous,
        );
    }
}

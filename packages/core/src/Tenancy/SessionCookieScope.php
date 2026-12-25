<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use RuntimeException;

/**
 * The session cookie belongs to one host (Phase 2 deliverable 3, task T9).
 *
 * `session.domain` decides which hosts a browser sends the session cookie to.
 * Unset means the cookie is host-only: the browser returns it to the exact host
 * that set it and to nothing else. Set to `.ots.test`, it is sent to **every**
 * practice subdomain as well.
 *
 * On a single-tenant application that is a convenience. Here it is a tenant
 * isolation failure of the plainest kind: the central session is cross-practice
 * by nature — the tenant picker lists every practice a person belongs to — and
 * one shared cookie would hand that session to each practice's own hostname,
 * where any script on any practice page could reach for it.
 *
 * ## Why this refusal is in task T9 and not in the session-security task
 *
 * Because of the clock. Before central sign-in a session cookie carried
 * nothing worth stealing; from task T9 it carries a verified identity, and
 * tasks T10 and T11 add a practice and a handoff to it. Deliverable 13 (task
 * T17) is about a session's *lifetime* — idle timeout, absolute timeout,
 * re-authentication, sign-out everywhere — and leaving *scope* to it would
 * ship three tasks' worth of identity-bearing cookies with no rule about who
 * receives them.
 *
 * ## An empty value is refused too, and not read as "unset"
 *
 * `SESSION_DOMAIN=` yields the **empty string**, not null: Laravel's
 * `Illuminate\Support\Env` special-cases only `true`, `false`, `empty`, `null`
 * and their parenthesised forms. An empty string happens to behave as host-only
 * today, so this refusal is about the statement rather than the symptom —
 * {@see CentralHosts} already sets the house rule for exactly this case:
 * "'unset' and 'set to nothing' are different statements and only one of them
 * is a request for the default".
 *
 * ## What it does not cover
 *
 * `session.secure`, which marks the cookie HTTPS-only and is unset here.
 * That is correct for local HTTP development and wrong in production, and it is
 * a deployment-hardening rule rather than something sign-in introduces: it
 * belongs with deliverable 13, which also knows what the production topology
 * looks like. `session.http_only` is already true and `session.same_site` is
 * already `lax`; the handoff of task T10 is the first thing that has to think
 * about `same_site`, because it is a navigation from the central host to a
 * practice host.
 *
 * Internal (decision 0014 section 3).
 */
final class SessionCookieScope
{
    /**
     * The configuration key this rule is about.
     */
    public const string CONFIG_KEY = 'session.domain';

    /**
     * The environment variable behind it, named in the failure so an operator
     * is told what to change rather than where the code looked.
     */
    public const string ENV_KEY = 'SESSION_DOMAIN';

    /**
     * Accept a configured value or throw.
     *
     * @param  mixed  $value  Whatever configuration holds, including null when
     *                        the environment variable is not set.
     *
     * @throws RuntimeException when the session cookie would reach more than
     *                          one host.
     */
    public static function assertHostOnly(mixed $value): void
    {
        if ($value === null) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Configuration [%s], from environment variable [%s], is set. The OTS session cookie is host-only: '
            .'a cookie scoped to a domain is sent to every practice subdomain under it, and the central '
            .'session is cross-practice by nature, so one shared cookie would hand a signed-in session to '
            .'every practice hostname on the platform. Remove [%s] from the environment entirely. An empty '
            .'value is not the same as an unset one and is refused here as well (decision 0003, '
            .'MASTERPLAN.md Phase 2 deliverable 3).',
            self::CONFIG_KEY,
            self::ENV_KEY,
            self::ENV_KEY,
        ));
    }
}

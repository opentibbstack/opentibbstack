<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Contracts\ChecksSubdomain;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Exceptions\TenantLookupUnavailable;
use PDOException;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\TenantFinder\TenantFinder;

/**
 * Finds the tenant a request belongs to, from its subdomain (Phase 1
 * deliverable 2, task T5).
 *
 * This is what `multitenancy.tenant_finder` points at. Spatie's own
 * DomainTenantFinder is not used: it matches a `domain` column against the
 * whole host, where OTS stores one `subdomain` label and resolves it under a
 * single central domain with one wildcard certificate (decisions 0003, 0002).
 *
 * ## What it reads
 *
 * The `Host` header, and nothing else.
 *
 * Not `Request::getHost()`, which consults `X-Forwarded-Host` whenever the
 * request arrives from a trusted proxy. Which proxies are trusted is a
 * middleware-time, per-deployment setting, and it must never be able to change
 * which tenant's records a request reaches: a forwarded header is a value a
 * client can send, and tenant resolution never comes from client input
 * (decision 0003, AGENTS.md rule 17). Reading the header directly means a
 * future trusted-proxy entry, or a misconfigured web server, cannot select a
 * tenant.
 *
 * Nothing is lost by stepping around Symfony's own host validation: a host
 * carrying a control character, a space or a junk byte cannot match the central
 * domain, and the label itself goes through ChecksSubdomain, which is stricter
 * than Symfony's check.
 *
 * ## What it does, once
 *
 *  1. normalise the Host header (lowercase, port off, one trailing dot off);
 *  2. ask CentralDomain for the single label below the central domain;
 *  3. call ChecksSubdomain::refusalFor() on that label exactly once;
 *  4. look the label up on the unique `subdomain` column.
 *
 * There is no second attempt with a repaired candidate, no trimming and no
 * stripping, as the ChecksSubdomain docblock requires of this caller. A refusal
 * at step 3 means no tenant, so a reserved or malformed label never reaches a
 * query.
 *
 * ## What it does not do
 *
 * **It does not look at the tenant's state.** A suspended, read-only or exited
 * tenant resolves exactly like an active one. What a state permits is enforced
 * on the server in one place per write path (tasks T10 and T11), and a finder
 * that quietly returned null for a suspended tenant would answer "this practice
 * does not exist" instead of the notice page decision 0008 requires.
 *
 * **It does not cache.** One indexed lookup per request, against a unique
 * index. Redis arrived in task T8, so a cache is now possible, but a resolution
 * cache is landlord-side state that has to be invalidated by tenant creation
 * (T6) and by every state change (T11), so it is that task's decision to make,
 * not this one's and not T8's.
 *
 * Task T11's answer is **no cache**, and it is recorded here because this is
 * where the question was left. The ordering guarantee T11 needs is that a tenant
 * resumed from `suspended` has its schema brought up to date before a request is
 * admitted for it, and that holds because the state is written last and this
 * reads the row. A cache would make the propagation of a state change depend on
 * invalidation working, so "the practice is live again" and "the practice is
 * suspended" would both be one missed invalidation away from being wrong. One
 * indexed read on a unique column is not the cost that buys that risk.
 *
 * **It does not log a failure.** `www.`, `autodiscover.` and a steady stream of
 * scanner hosts arrive on any public wildcard domain, so a line per miss is a
 * log flood written from an untrusted string. Neither the raw host nor the
 * sanitised candidate reaches the log here. The one resolution failure that is
 * reported is TenantLookupUnavailable, which carries no host at all.
 *
 * ## The lookup happens at most once per request
 *
 * The tenant, including a null result, is memoised on the request object.
 *
 * Two callers reach this finder for the same request: spatie's own
 * determination, which runs while the service providers boot, and OTS's
 * ResolveTenant middleware, which runs first in the middleware stack. The boot
 * pass is skipped for console processes — which includes the test runner — so
 * in production the boot pass resolves and the middleware finds the memo, and
 * under the test runner the middleware is the only caller. Either way the
 * landlord database is asked once.
 *
 * The memo is set even when the answer is null, and read with has() rather than
 * a null check, so "we looked and there is no such tenant" is not looked up a
 * second time. It lives on the request, so it cannot outlive the request or
 * leak between requests in a long-running worker.
 *
 * Internal (decision 0014 section 3).
 */
final class SubdomainTenantFinder extends TenantFinder
{
    /**
     * The request attribute the resolved tenant, or null, is memoised under.
     */
    public const string ATTRIBUTE = 'ots.resolved_tenant';

    /**
     * @param  Closure(): (IsTenant&Model)  $tenants  The configured tenant model, as a
     *                                                factory rather than an instance,
     *                                                so that the binding spatie makes
     *                                                from `multitenancy.tenant_model`
     *                                                is resolved when a request needs
     *                                                it rather than while providers are
     *                                                still registering.
     */
    public function __construct(
        private readonly CentralDomain $centralDomain,
        private readonly ChecksSubdomain $checker,
        private readonly Closure $tenants,
    ) {}

    public function findForRequest(Request $request): ?IsTenant
    {
        if ($request->attributes->has(self::ATTRIBUTE)) {
            $memo = $request->attributes->get(self::ATTRIBUTE);

            return $memo instanceof IsTenant ? $memo : null;
        }

        $tenant = $this->lookUp($request);

        $request->attributes->set(self::ATTRIBUTE, $tenant);

        return $tenant;
    }

    /**
     * @throws TenantLookupUnavailable when the landlord database cannot be
     *                                 reached.
     */
    private function lookUp(Request $request): ?IsTenant
    {
        $host = CentralDomain::hostFromHeader((string) $request->headers->get('host', ''));

        $label = $this->centralDomain->labelFor($host);

        if ($label === null) {
            return null;
        }

        if ($this->checker->refusalFor($label) !== null) {
            return null;
        }

        return $this->tenantWithSubdomain($label);
    }

    /**
     * The one query this class makes.
     *
     * The model comes from `multitenancy.tenant_model` and pins itself to the
     * landlord connection, so no connection and no database name is named here
     * (AGENTS.md rule 5). The column is unique, so first() is the whole answer.
     *
     * @throws TenantLookupUnavailable
     */
    private function tenantWithSubdomain(string $subdomain): ?IsTenant
    {
        $model = ($this->tenants)();

        try {
            $tenant = $model->newQuery()->where('subdomain', $subdomain)->first();
        } catch (PDOException $exception) {
            // QueryException extends PDOException, and a connection that
            // cannot be established throws the bare PDOException from the
            // connector, so one catch covers both. Deliberately not caught and
            // turned into "no tenant": see TenantLookupUnavailable.
            //
            // The driver's exception itself is not carried out of here, only
            // its codes. A QueryException on this query would carry the
            // subdomain — it is the one binding — and both kinds carry the
            // host, the port and the database name; this exception reaches the
            // log on every request for as long as the outage lasts, and the
            // subdomain comes from the Host header (AGENTS.md rule 11).
            // See DriverDiagnosis.
            throw TenantLookupUnavailable::whileResolvingSubdomain(DriverDiagnosis::of($exception));
        }

        return $tenant instanceof IsTenant ? $tenant : null;
    }
}

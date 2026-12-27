<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * Which central hosts the handoff can work from, and which one a browser goes
 * back to (Phase 2 deliverable 3, decision 0024 sections 4 and 5, task T10).
 *
 * ## Why a central host can be unable to hand off
 *
 * The last leg of the handoff is a form POST from a central host to a practice
 * host, carrying the practice host's own session cookie — the cookie that holds
 * the browser handle the token is bound to. `session.same_site` is `lax`, and a
 * browser sends a Lax cookie on a cross-origin POST only when the two hosts are
 * **same-site**, which it decides on the registrable domain. So the handoff works
 * from `auth.ots.test` to `demo.ots.test`, and does not work from
 * `auth.example.test` to `demo.ots.test`.
 *
 * {@see CentralHosts} accepts a host outside the tenant domain space on purpose —
 * "a host outside the domain is accepted for the same kind of reason — no tenant
 * can sit there at all" — and that stays true: a central surface that never hands
 * off, a status page, a Phase 9 portal on its own domain, is a legitimate entry.
 * What this class says is narrower: **that host cannot start a handoff**, and the
 * refusal is the ordinary one sentence rather than a boot failure.
 *
 * ## The test is a plain suffix check on a dot boundary
 *
 * A host may hand off when it **is** the tenant domain space or **sits under it**:
 * `ots.test` and `demo.ots.test` and `a.b.ots.test`, and nothing else. That is
 * `$host === $domain || str_ends_with($host, '.'.$domain)`, which is two string
 * comparisons and no data file.
 *
 * It is deliberately **not** a registrable-domain test, and it refuses hosts a
 * browser would call same-site. `auth.example.test` and `demo.example.test` share
 * a registrable domain and are same-site, so the POST would work there — but
 * deciding that correctly needs a public suffix list, because "the last two
 * labels" is wrong for every `co.uk`-shaped domain, and a public suffix list is a
 * dependency, a data file that goes stale and a new way for the application to
 * refuse to start. The check here is conservative in the safe direction: every
 * host it permits really is same-site with every practice, and a host it refuses
 * is refused with an answer rather than with a broken page.
 *
 * The practical cost is one deployment shape: a platform that wants its sign-in
 * host beside its practices rather than under them has to move it under them.
 * Recorded in MASTERPLAN.
 *
 * ## Resolving where a browser goes back to
 *
 * A central session cookie is host-only (`SessionCookieScope`), so somebody signed
 * in on `ots.test` has no session on `auth.ots.test`: the handoff has to return to
 * the host it started on, not to the canonical one. The practice host is told
 * which that was, in a query parameter, and {@see resolveCentralHost()} is what
 * stops that parameter being an open redirect — a value that is not a configured
 * central host, or is one that cannot hand off, is replaced by the canonical host
 * rather than used.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class HandoffHosts
{
    public function __construct(
        private CentralHosts $hosts,
        private CentralDomain $domain,
    ) {}

    /**
     * Whether this host may start or finish a handoff.
     *
     * Both halves are required: it has to be a host the platform serves
     * centrally at all, and it has to be same-site with every practice.
     *
     * @param  string  $host  A normalised host, as
     *                        {@see CentralDomain::hostFromHeader()} returns one.
     */
    public function permits(string $host): bool
    {
        return $this->hosts->includes($host) && $this->isUnderTenantDomain($host);
    }

    /**
     * The central host a browser in this handoff should be sent back to.
     *
     * The candidate when it is a central host that may hand off, and the
     * canonical host otherwise — including when the candidate is null, empty, a
     * host nobody configured, or a central host that cannot hand off. It is never
     * an error: an attacker who puts their own host in the query gets the
     * platform's own sign-in host back, which is the behaviour an open-redirect
     * check is for.
     *
     * The candidate is normalised the one way the host gate normalises a Host
     * header, so `AUTH.OTS.TEST` and `auth.ots.test.` are the same candidate and
     * neither can slip past a list that holds only the normalised form.
     *
     * @param  string|null  $candidate  Whatever arrived, including nothing.
     */
    public function resolveCentralHost(?string $candidate): string
    {
        if (is_string($candidate) && $candidate !== '') {
            $host = CentralDomain::hostFromHeader($candidate);

            if ($this->permits($host)) {
                return $host;
            }
        }

        return $this->hosts->canonical();
    }

    /**
     * Whether the canonical central host can hand off at all.
     *
     * The fallback in {@see resolveCentralHost()} is only safe if the host it
     * falls back to works, and on a platform whose canonical host sits outside
     * the tenant domain space it does not. Asked by the issue leg, which refuses
     * rather than minting a token nobody can spend.
     */
    public function canonicalPermits(): bool
    {
        return $this->permits($this->hosts->canonical());
    }

    /**
     * Whether this host is the tenant domain space or sits under it.
     *
     * The dot is part of the comparison, so `notots.test` is not under
     * `ots.test`: without it a suffix test would treat any host ending in those
     * characters as same-site, which is the classic way a suffix check becomes a
     * hole.
     */
    private function isUnderTenantDomain(string $host): bool
    {
        return $host === $this->domain->domain
            || str_ends_with($host, '.'.$this->domain->domain);
    }
}

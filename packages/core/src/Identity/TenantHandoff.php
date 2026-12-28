<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use OpenTibbStack\Core\Contracts\HandsOffToTenant;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\HandoffHosts;
use OpenTibbStack\Core\Tenancy\TenantHost;
use SensitiveParameter;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * The four legs of the handoff, in order (Phase 2 deliverable 3, decision 0024,
 * task T10).
 *
 * The implementation behind {@see HandsOffToTenant}, and deliberately a **third**
 * class rather than a method on either of the two that do the work:
 * {@see HandoffTokens} owns rows and hashing and knows nothing about sessions or
 * the guard, and {@see SignInSession} owns the guard and the exchange transaction
 * and knows nothing about the handoff's own session keys. This class is the order
 * of the legs and nothing else — it resolves what each leg needs, asks one of
 * those two, and answers an origin.
 *
 * {@see leave()} is the way out and not a fifth leg: it reads the central host
 * the practice session has been holding since leg 2, then asks
 * {@see SignInSession} to end and audit the session. The order is the whole
 * method — ending the session is what destroys the thing it has to answer with.
 *
 * ## There is no construction cycle, and that is why the split is this way round
 *
 * `AuditLog` holds `Audit\ActorResolver`, which holds a closure naming
 * {@see SignInSession} rather than the guard (decision 0022 section 3), and the
 * closure is invoked at write time and never while anything is constructed. This
 * class sits on top of all of it:
 *
 *     TenantHandoff → SignInSession → { WritesAudit, HandoffAdmission, HandoffTokens }
 *                   → HandoffTokens → { WritesAudit, HandoffAdmission, CredentialVersion, … }
 *                   → HandoffAdmission → { SignableIdentity, TenantMembership, CredentialVersion }
 *                   → HandoffSession, HandoffHosts
 *
 * Nothing in that list points back at anything above it: `HandoffTokens` does not
 * name `SignInSession`, `HandoffAdmission` does not name `HandoffTokens`, and
 * nothing names this class. Resolving any of them in any order terminates, which
 * is the property the closure in `ActorResolver` was introduced to protect and
 * which this task had to be careful not to break — a `HandoffTokens` that reached
 * for `SignInSession` to sign somebody in, or a `SignInSession` that reached for
 * this class, would have been a cycle through `WritesAudit`.
 *
 * ## Origins, never paths
 *
 * Every leg answers `https://host` and no more. The paths are the application's
 * own routes, core does not know them, and an implementation that built one
 * would be core naming an app route. See {@see HandsOffToTenant}.
 *
 * ## What each leg refuses, and how much it says
 *
 * Nothing. Every refusal is `null`, or `entered: false`, and the application
 * shows one sentence for all of them. A membership that does not exist, a
 * membership belonging to somebody else, an account that may not sign in, a
 * suspended practice, an exited practice, a central host that cannot hand off, a
 * handle that is not a handle, a stale credential version, a token that was
 * spent, a token that expired, a token for another practice: one answer
 * (decision 0024 section 8), and `suspended` and `exited` in particular are
 * indistinguishable and name no practice (decision 0015).
 *
 * The one exception is the shape of the **exchange** answer, and it depends on
 * the browser handle and never on the token (decision 0024 section 6): a browser
 * that holds a live handle did leg 2 on this host a moment ago and is sent back
 * to the central host, and a browser that does not gets the neutral not-found
 * page, which is what a stranger gets. Telling a dead token from an unknown one
 * would say that the dead one was real.
 *
 * Internal (decision 0014 section 3). An application names the contract.
 */
final readonly class TenantHandoff implements HandsOffToTenant
{
    /**
     * @param  Closure(): (IsTenant)  $tenants  The configured tenant model, as a
     *                                          factory — the shape the access
     *                                          middleware take it in, and for the
     *                                          same reason: the binding is
     *                                          spatie's, made from
     *                                          `multitenancy.tenant_model` while
     *                                          the application boots.
     */
    public function __construct(
        private HandoffSession $session,
        private HandoffTokens $tokens,
        private HandoffAdmission $admission,
        private SignInSession $signIn,
        private PendingSecondFactor $pending,
        private HandoffHosts $hosts,
        private CentralDomain $domain,
        private SessionLifetime $lifetime,
        private LoginGuard $guard,
        private Closure $tenants,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function start(int $membershipId, string $centralHost): ?string
    {
        // A central host that is not same-site with the tenant domain space
        // cannot finish the handoff, so it does not start one (decision 0024
        // section 4). Refused here rather than discovered on the last leg, and
        // with the same sentence as everything else.
        if (! $this->hosts->permits(CentralDomain::hostFromHeader($centralHost))) {
            return null;
        }

        $identityId = $this->signIn->signedInIdentityId();

        if ($identityId === null) {
            return null;
        }

        // The membership row, by the id the request named — and then refused
        // unless it is this person's. The client names a row that already
        // encodes the pairing, so there is nothing here to enumerate that is not
        // already the requester's own, and the tenant is never named by the
        // client at all (AGENTS.md rule 17).
        $membership = IdentityTenant::query()->whereKey($membershipId)->first();

        if (! $membership instanceof IdentityTenant || $membership->identity_id !== $identityId) {
            return null;
        }

        $identity = $this->identityFor($identityId);
        $tenant = $this->tenantFor($membership->tenant_id);

        if (! $identity instanceof Identity || ! $tenant instanceof Tenant) {
            return null;
        }

        if (! $this->admission->permitsIssue($identity, $tenant)) {
            return null;
        }

        $tenantId = $tenant->getKey();

        if (! is_int($tenantId)) {
            return null;
        }

        $this->session->rememberTenant($tenantId);

        return TenantHost::originFor($tenant, $this->domain);
    }

    /**
     * {@inheritDoc}
     */
    public function arrive(?string $centralHost): array
    {
        // Validated, never trusted: a host nobody configured, or a configured one
        // that cannot hand off, becomes the canonical central host rather than a
        // redirect target (decision 0024 section 5). This is the open-redirect
        // check, and it is the only thing standing between a query parameter and
        // a browser being sent to somebody else's site.
        $host = $this->hosts->resolveCentralHost($centralHost);

        return [
            'origin' => TenantHost::originForHost($host),
            'handle' => $this->session->beginHandle($host),
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function issue(#[SensitiveParameter] string $browserHandle): ?array
    {
        if (! HandoffCode::isHandle($browserHandle)) {
            return null;
        }

        $identityId = $this->signIn->signedInIdentityId();
        $tenantId = $this->session->tenantId();

        if ($identityId === null || $tenantId === null) {
            return null;
        }

        // A ceiling and not a ladder (task T18, decision 0027): this leg mints a
        // row and spends one bcrypt hash per press, and nothing here is being
        // guessed — the person is already signed in. Twenty in ten minutes is more
        // practices than anybody enters and far fewer than a lever. Counted before
        // the two reads and before the token transaction. There is no limit on the
        // other three legs: leg 1 writes only this session, leg 2 writes only the
        // practice host's own session, and leg 4 burns the handle on its first
        // attempt whatever the answer (decision 0024 section 3).
        $this->guard->ceiling(
            AttemptCounter::CEILING_HANDOFF_ISSUE_NAME,
            $identityId,
            AttemptCounter::CEILING_HANDOFF_ISSUE,
        );

        $identity = $this->identityFor($identityId);
        $tenant = $this->tenantFor($tenantId);

        if (! $identity instanceof Identity || ! $tenant instanceof Tenant) {
            return null;
        }

        // The factor the central sign-in passed, carried onto the practice
        // session by the exchange, for task T17. Read through the one reader, so
        // that a session which has no pass carries none.
        $token = $this->tokens->issue(
            $identity,
            $tenant,
            $browserHandle,
            $this->pending->factorPassedAt(),
            $this->pending->factorMethod(),
            // The absolute deadline travels with the token, so that entering a
            // practice never extends it (task T17, decision 0026 section 7).
            $this->lifetime->startedAt(),
        );

        if ($token === null) {
            return null;
        }

        // Only on success. A reload of this leg then mints nothing, which is what
        // stops one choice of practice becoming two tokens; a *refused* leg keeps
        // the choice, so that a person whose practice was briefly unreachable can
        // press the button again rather than starting over.
        $this->session->forgetTenant();

        return [
            'origin' => TenantHost::originFor($tenant, $this->domain),
            'token' => $token,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function enter(#[SensitiveParameter] string $token): array
    {
        if ($this->session->handle() === null) {
            // No live handle: this browser did not do leg 2 on this host, or did
            // it too long ago. The neutral not-found page, with no query run and
            // no hash spent — the answer already differs from the one a browser
            // with a handle gets, so nothing is learned from the cost, and a
            // cheap refusal is what keeps an unauthenticated POST cheap.
            return self::refused(null);
        }

        // Where a refused browser goes, decided before anything is spent and from
        // the handle alone. The host is kept as well as the origin, because an
        // accepted exchange has to write it back (below).
        $centralHost = $this->hosts->resolveCentralHost($this->session->centralHost());

        $refusalOrigin = TenantHost::originForHost($centralHost);

        try {
            $row = $this->tokens->verify($token);

            if ($row === null) {
                return self::refused($refusalOrigin);
            }

            // The binding (decision 0024 section 3). After the one hash
            // comparison and before anything is spent, so a mismatch leaves the
            // token exactly as it was for the browser it really belongs to.
            if (! $this->session->handleMatches($row->browser_handle)) {
                return self::refused($refusalOrigin);
            }

            $tenant = $this->currentTenant();

            // A token for another practice, presented on this one. The row names
            // the practice; the host decided which one is current.
            if (! $tenant instanceof Tenant || $tenant->getKey() !== $row->tenant_id) {
                return self::refused($refusalOrigin);
            }

            $identity = $this->identityFor($row->identity_id);

            if (! $identity instanceof Identity) {
                return self::refused($refusalOrigin);
            }

            $entered = $this->signIn->completeFromHandoff($row, $identity, $tenant);

            if (! $entered) {
                return self::refused($refusalOrigin);
            }

            // Written back after the exchange, from the host resolved before it.
            // An exchange that found somebody else signed in on this host ended
            // that session, and `invalidate()` took this key with it — so without
            // this, the sign-out control on the practice page would send the
            // person who has just entered to the canonical central host rather
            // than to the one they hold a session on. The value is the validated
            // one, never anything that arrived with this request.
            $this->session->rememberCentralHost($centralHost);

            return ['entered' => true, 'refusal_origin' => null];
        } finally {
            // Whatever happened, including a throw: a handle that survived a
            // refusal would be a live secret somebody could keep presenting
            // tokens against, and one that survived an acceptance would be a live
            // secret with nothing left to bind (decision 0024 section 3).
            $this->session->forgetHandle();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function leave(): string
    {
        // Read and resolved **first**. `signOut()` invalidates the whole session
        // store, which takes the central host with it, so a sign-out that read it
        // afterwards would always answer the canonical host — and a browser signed
        // in on `ots.test` holds no session on `auth.ots.test`.
        $host = $this->hosts->resolveCentralHost($this->session->centralHost());

        // Ends the session and audits it, with the practice on the entry because
        // this is a sign-out inside one. Nothing here clears the handoff keys
        // separately: invalidating the store is what ends the session, and it
        // takes every one of them.
        $this->signIn->signOut();

        return TenantHost::originForHost($host);
    }

    /**
     * One refusal shape, so a caller cannot build a different one by hand.
     *
     * @return array{entered: false, refusal_origin: ?string}
     */
    private static function refused(?string $origin): array
    {
        return ['entered' => false, 'refusal_origin' => $origin];
    }

    /**
     * The practice this request was resolved to, or null.
     */
    private function currentTenant(): ?Tenant
    {
        $model = ($this->tenants)();

        if (! $model::checkCurrent()) {
            return null;
        }

        $tenant = $model::current();

        return $tenant instanceof Tenant ? $tenant : null;
    }

    /**
     * The identity row, read fresh from the landlord database.
     */
    private function identityFor(int $identityId): ?Identity
    {
        $identity = Identity::query()->whereKey($identityId)->first();

        return $identity instanceof Identity ? $identity : null;
    }

    /**
     * The tenant row, read fresh from the landlord database with no cache, as
     * every admission point in OTS reads one for its own unit of work.
     */
    private function tenantFor(int $tenantId): ?Tenant
    {
        $tenant = Tenant::query()->whereKey($tenantId)->first();

        return $tenant instanceof Tenant ? $tenant : null;
    }
}

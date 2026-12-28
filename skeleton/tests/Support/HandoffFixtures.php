<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\HandsOffToTenant;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\HandoffSession;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Identity\HandoffTokens;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;

/**
 * Fixtures for the handoff from a central host to a practice (Phase 2
 * deliverable 3, decision 0024, task T10).
 *
 * ## Why the legs are driven through the contract and not through routes
 *
 * PR A registers no route and ships no page: the four screens are PR B. So the
 * legs are driven through `OpenTibbStack\Core\Contracts\HandsOffToTenant`, which
 * is the published surface those screens will call and nothing more than they
 * call. What is not exercised here is the application's own redirecting, which is
 * PR B's to test.
 *
 * ## One session, two hosts, and what that costs
 *
 * In a feature test the session store is one in-memory attribute bag for the
 * whole test — Laravel's `Store::loadSession()` merges the handler's data into
 * what is already there, which is what gives Pest its session continuity without
 * a cookie jar. So a test cannot hold a *separate* central and practice session
 * the way a browser does, and these fixtures do not pretend to: what they switch
 * is the **current tenant**, which is what decides whether a leg is running on a
 * practice host.
 *
 * The one thing that really needs two browsers — a token bound to one browser
 * presented from another — is expressed exactly: {@see handoffArrive()} mints a
 * fresh handle, so calling it again is a second browser's handle in the place the
 * exchange reads, and the first token is then bound to a handle nothing holds.
 * That is the forced-sign-in attack, and it is the same comparison that refuses
 * it.
 */
trait HandoffFixtures
{
    /**
     * The central host the suite's configuration serves centrally.
     *
     * `OTS_CENTRAL_HOSTS` is pinned to `ots.test` in phpunit.xml, which is also
     * the tenant domain space, so it is a host the handoff may run from.
     */
    protected const string CENTRAL = 'ots.test';

    /**
     * One practice, as a landlord row.
     *
     * No database behind it. Nothing in the handoff touches a tenant database —
     * the token row, the identity, the membership and the audit entry are all on
     * the landlord connection, and the session is in Redis — so a row is enough
     * for everything but the `ots.can` proof, which uses a real tenant.
     *
     * `$name` defaults to `Practice <subdomain>`, which is what every caller
     * before task T11 relied on. T11 put the name on the picker, so the tests of
     * its ordering and its escaping have to be able to name a practice something
     * that is not derived from its subdomain.
     */
    protected function handoffPractice(
        string $subdomain = 'handoff',
        TenantState $state = TenantState::Active,
        ?string $name = null,
    ): Tenant {
        $tenant = new Tenant;

        $tenant->forceFill([
            'name' => $name ?? 'Practice '.$subdomain,
            'subdomain' => $subdomain,
            'database' => 'ots_tenant_'.$subdomain,
            'db_username' => 'ots_t_'.$subdomain,
            'db_password' => 'tenant-db-password-'.$subdomain,
            'state' => $state,
        ]);

        $tenant->save();

        return $tenant;
    }

    /**
     * One membership, written directly.
     *
     * Not through `AddIdentityMembership`, deliberately: that service audits what
     * it writes, and a fixture that added an entry to the log would make every
     * assertion about what the handoff audited count one row too many.
     */
    protected function handoffMembership(Identity $identity, Tenant $tenant): IdentityTenant
    {
        $membership = new IdentityTenant;

        $membership->forceFill([
            'identity_id' => $identity->getKey(),
            'tenant_id' => $tenant->getKey(),
        ]);

        $membership->save();

        return $membership;
    }

    /**
     * The published surface the screens will call.
     */
    protected function handoff(): HandsOffToTenant
    {
        return app(HandsOffToTenant::class);
    }

    /**
     * Leg 1, on a central host: choose a practice.
     *
     * @return string|null The practice origin, or null for a refusal.
     */
    protected function handoffStart(IdentityTenant $membership, string $centralHost = self::CENTRAL): ?string
    {
        Tenant::forgetCurrent();

        $id = $membership->getKey();

        return $this->handoff()->start(is_int($id) ? $id : 0, $centralHost);
    }

    /**
     * Leg 2, on the practice host: mint a browser handle.
     *
     * Calling it twice is a second browser, for the reason the trait docblock
     * gives.
     *
     * @return array{origin: string, handle: string}
     */
    protected function handoffArrive(Tenant $tenant, ?string $centralHost = self::CENTRAL): array
    {
        $tenant->makeCurrent();

        return $this->handoff()->arrive($centralHost);
    }

    /**
     * Leg 3, on a central host: mint the token.
     */
    protected function handoffIssue(string $handle): ?array
    {
        Tenant::forgetCurrent();

        return $this->handoff()->issue($handle);
    }

    /**
     * Leg 4, on the practice host: spend the token.
     *
     * @return array{entered: bool, refusal_origin: ?string}
     */
    protected function handoffEnter(Tenant $tenant, string $token): array
    {
        $tenant->makeCurrent();

        return $this->handoff()->enter($token);
    }

    /**
     * All four legs, for a test whose subject is what happens afterwards.
     *
     * @return string|null The token, or null if any leg refused.
     */
    protected function handoffToken(IdentityTenant $membership, Tenant $tenant): ?string
    {
        if ($this->handoffStart($membership) === null) {
            return null;
        }

        $arrival = $this->handoffArrive($tenant);

        $issued = $this->handoffIssue($arrival['handle']);

        return $issued === null ? null : $issued['token'];
    }

    /**
     * Leg 3 for an identity other than the signed-in one.
     *
     * The real issue service, called with an identity the test names rather than
     * one the guard reports — which is the only way to express "this browser is
     * signed in on the practice host as somebody else" in a suite where the
     * central and practice sessions are one attribute bag. Everything the service
     * does is unchanged: it locks the identity row, admits the pairing, sweeps,
     * inserts and audits.
     */
    protected function handoffIssueFor(Identity $identity, Tenant $tenant, string $handle): ?string
    {
        // Read fresh, because the service is contracted to be handed a row read
        // from the landlord database and not a model a fixture has been carrying
        // around: `CreateIdentity` returns an instance from before
        // `SetIdentityPassword` ran, so a stale one has a null password and would
        // be refused for a reason that has nothing to do with the test.
        $fresh = Identity::query()->whereKey($identity->getKey())->first();

        if (! $fresh instanceof Identity) {
            return null;
        }

        // The sixth argument is task T17's: the absolute deadline's origin, which
        // a token has to carry or the practice session it opens has no deadline to
        // be judged against. `issue()` refuses a null, so this fixture supplies
        // what a central session's own stamp would have.
        return app(HandoffTokens::class)->issue(
            $fresh,
            $tenant,
            $handle,
            now()->getTimestamp(),
            'totp',
            now()->getTimestamp(),
        );
    }

    /**
     * The token rows an identity holds, oldest first.
     *
     * @return list<HandoffToken>
     */
    protected function handoffRows(int $identityId): array
    {
        return HandoffToken::query()
            ->where('identity_id', $identityId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * The one row a token names, read through the query builder so no cast or
     * hidden-attribute rule hides a column this suite is asserting about.
     */
    protected function handoffRowValues(int $id): ?object
    {
        $row = DB::connection(LandlordMigrations::CONNECTION)
            ->table(HandoffToken::TABLE)
            ->where('id', $id)
            ->first();

        return is_object($row) ? $row : null;
    }

    /**
     * The browser handle this session currently holds, read from the raw key.
     *
     * The one place in the suite that reads it that way, and only to assert that
     * the service forgot it. Production code reads it through
     * `Identity\HandoffSession`, which `GuardCallBoundaryTest` pins.
     */
    protected function handoffSessionHandle(): ?string
    {
        $value = session()->get(HandoffSession::HANDLE_KEY);

        return is_string($value) ? $value : null;
    }
}

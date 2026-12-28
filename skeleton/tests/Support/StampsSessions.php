<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTibbStack\Core\Identity\CredentialVersion;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\SessionDeadlines;
use OpenTibbStack\Core\Identity\SessionLifetime;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Signing in a test the way the real flow does, stamps included (MASTERPLAN
 * Phase 2 deliverable 13, task T17).
 *
 * ## Why this exists
 *
 * `actingAs()` sets the guard's user directly and writes no session state at all,
 * which was harmless while nothing read any. From task T17 a signed-in session
 * carries three stamps ({@see SessionLifetime}) and
 * `Identity\EnforceSessionLifetime` ends a signed-in session that has none — so
 * a bare `actingAs()` is now a session the platform refuses, and a test using one
 * would be asserting against a state production never produces.
 *
 * The honest fix is not to switch the gate off for tests, and not to let an
 * unstamped session through under the runner: either would be a rule that holds
 * everywhere except where it is checked. It is to make the fixture do what the
 * sign-in does. {@see totpSignedIn()} in {@see TotpFixtures} already does — it
 * goes through the real screens — and this trait is for the tests that cannot
 * afford the full flow because they are about something else entirely, such as
 * the permission gate.
 *
 * ## The deadlines are set here, not in phpunit.xml
 *
 * `skeleton/phpunit.xml` pins no `OTS_SESSION_` variable, and Laravel loads
 * `.env` immutably, so a developer's own `.env` would otherwise reach the suite
 * and a test about a 60-minute window would silently run with theirs. Every test
 * that cares sets the numbers through configuration, which is read per call
 * ({@see SessionDeadlines}).
 */
trait StampsSessions
{
    /**
     * Sign in as this identity, with the stamps a real sign-in would have left.
     *
     * The credential version comes off the row rather than from a literal, so a
     * fixture cannot drift from whatever the account has actually been through.
     *
     * @param  int|null  $startedAt  When the central sign-in happened. Defaults
     *                               to now.
     * @param  int|null  $seenAt  The last request that counted as activity.
     *                            Defaults to `$startedAt`.
     * @param  int|null  $version  The credential version. Defaults to the row's.
     * @param  string|null  $recentMethod  Which factor to record a {@see RecentFactor}
     *                                     pass for, or null for none. A real
     *                                     sign-in records one for `totp` and
     *                                     `passkey` and records nothing for
     *                                     `recovery`, so this writes exactly those
     *                                     three keys through the same constants
     *                                     and nothing else.
     * @param  int|null  $recentAt  When that factor was checked. Defaults to
     *                              `$startedAt`, which is what a sign-in with no
     *                              pause between the factor and the Continue press
     *                              leaves.
     */
    protected function signedInWithStamps(
        Identity $identity,
        ?int $startedAt = null,
        ?int $seenAt = null,
        ?int $version = null,
        ?string $recentMethod = null,
        ?int $recentAt = null,
    ): static {
        $at = $startedAt ?? time();

        // Read fresh, always. A model a fixture has been carrying around can be
        // older than the row — `CreateIdentity` hands back an instance from before
        // `SetIdentityPassword` raised the credential version — and `actingAs()`
        // memoises whatever it is given for the rest of the test. A stale one
        // would make every request look like a revoked session and every
        // assertion below would be about the session gate.
        $fresh = $identity->fresh() ?? $identity;

        $this->actingAs($fresh);

        $stamps = [
            SessionLifetime::STARTED_AT_KEY => $at,
            SessionLifetime::SEEN_AT_KEY => $seenAt ?? $at,
            SessionLifetime::VERSION_KEY => $version ?? CredentialVersion::onRow($fresh),
        ];

        if ($recentMethod !== null) {
            // Exactly what `SignInSession::complete()` records, through the same
            // constants: the time the factor was **checked**, which kind it was,
            // and whose it is. A fixture that wrote two of the three would be a
            // fixture exercising a state production never produces.
            $stamps[RecentFactor::AT_KEY] = $recentAt ?? $at;
            $stamps[RecentFactor::METHOD_KEY] = $recentMethod;
            $stamps[RecentFactor::IDENTITY_KEY] = $fresh->getKey();
        }

        $this->withSession($stamps);

        return $this;
    }

    /**
     * Make the next request resolve the identity from the database again.
     *
     * The guard is a singleton in the container, and `Auth::login()` memoises the
     * model it was handed — so inside one test, every later request sees the row
     * as it stood when the sign-in happened. A real request has a fresh guard and
     * resolves the account through the user provider, which is a `SELECT`.
     *
     * Any test that changes the identity row and then expects the **next**
     * request to notice has to say so, or it is asserting against a model from
     * before the change. It is the call `SignOutTest` already makes for the same
     * reason.
     */
    protected function forgetResolvedGuards(): void
    {
        $this->app?->make('auth')->forgetGuards();
    }

    /**
     * The three stamps this session holds, as the gate reads them.
     *
     * @return array{started_at: int|null, seen_at: int|null, version: int|null}
     */
    protected function sessionStamps(): array
    {
        $lifetime = $this->app?->make(SessionLifetime::class);

        return [
            'started_at' => $lifetime?->startedAt(),
            'seen_at' => $lifetime?->seenAt(),
            'version' => $lifetime?->version(),
        ];
    }

    /**
     * Set both deadlines for this test, in the units an operator writes them in.
     *
     * The absolute limit may not be shorter than the idle one — boot refuses such
     * a pair — so a caller that lowers the idle limit alone is left with a valid
     * configuration rather than an impossible one.
     */
    protected function withDeadlines(int $idleMinutes, int $absoluteHours): void
    {
        config()->set(SessionDeadlines::IDLE_CONFIG_KEY, $idleMinutes);
        config()->set(SessionDeadlines::ABSOLUTE_CONFIG_KEY, $absoluteHours);
    }
}

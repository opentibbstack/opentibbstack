<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Contracts\Cookie\QueueingFactory as CookieJar;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Console\LandlordMigrations;
use SensitiveParameter;
use Throwable;

/**
 * The allowance a browser keeps because it has signed in here before (Phase 2
 * deliverable 14, decision 0027, task T18).
 *
 * ## What it is for
 *
 * A stranger who knows nothing but somebody's address can fill that address's
 * shared password ladder and keep it full. The worst that does is make the
 * address wait — a wait is all this release has — but a wait is still somebody
 * unable to start work. This is the answer: a browser that has **completed** a
 * sign-in for this account gets a password ladder of its own, so the shared
 * ladder being full says nothing about what the owner's own machine may do.
 *
 * ## What it buys, and what it must never buy
 *
 * One thing: a separate password-stage ladder. It is a cookie, so it is a claim
 * (AGENTS.md rule 17), and it is bound on the server by a row that this platform
 * wrote. It does **not** skip the password, does not count as a second factor,
 * does not touch the shared second-factor counter, and does not shorten a wait
 * already in force on its own ladder. Somebody who steals the cookie gets the
 * right to be rate limited separately and nothing else.
 *
 * ## One handle, several accounts
 *
 * A practice computer is shared, so a handle is not a person. One cookie value may
 * carry rows for several identities ({@see KnownBrowser}, unique on
 * `(handle, identity_id)`), and the ladder is chosen by the pair rather than by
 * the handle — two people at one machine never share a ladder.
 *
 * ## The ninety days are enforced here
 *
 * A browser keeps sending a cookie long after it stops meaning anything. The
 * cookie's own `Max-Age` is a courtesy; {@see KnownBrowser::LIFETIME_DAYS} from
 * `last_seen_at` is the rule, applied in the query, so a stale cookie matches
 * nothing. A cookie value that matches no live row at all is replaced with a
 * fresh handle at the next completed sign-in.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class KnownBrowsers
{
    /**
     * The cookie the handle travels in.
     *
     * Encrypted by Laravel's cookie middleware like every other cookie this
     * application sets, host-only like the session cookie
     * (`Tenancy\SessionCookieScope`), `HttpOnly` because no script has any
     * business reading it, and `SameSite=Lax` for the reason decision 0026
     * section 10 gives: `strict` would withhold it on the handoff's cross-host
     * POST.
     */
    public const string COOKIE = 'ots_known_browser';

    /**
     * How long the cookie is offered for, in minutes.
     *
     * The same ninety days the row is live for, so a browser that is still being
     * used keeps one cookie rather than being handed a new handle every time the
     * cookie expires before the row does.
     */
    public const int COOKIE_MINUTES = KnownBrowser::LIFETIME_DAYS * 24 * 60;

    /**
     * @param  Closure(): Request  $request  The current request, resolved per
     *                                       call rather than injected, so one
     *                                       singleton serves every request in a
     *                                       long-running worker.
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can freeze it.
     * @param  Closure(): bool  $secureCookies  Whether cookies may be marked
     *                                          secure, which is false only in the
     *                                          two environments
     *                                          `Tenancy\RedisRequirements`
     *                                          already relaxes.
     */
    public function __construct(
        private DatabaseManager $databaseManager,
        private CookieJar $cookies,
        private Closure $request,
        private Closure $now,
        private Closure $secureCookies,
    ) {}

    /**
     * The row id whose ladder this browser may use for this account, or null.
     *
     * Null for a browser with no cookie, a cookie that is not a handle, a handle
     * this account has never completed a sign-in from, and a row older than
     * {@see KnownBrowser::LIFETIME_DAYS}. All four mean the same thing to the
     * caller, which is that the shared ladder applies.
     *
     * A database that cannot be read answers null and is reported: the shared
     * ladder is the safe answer, and the landlord outage is about to be reported
     * honestly by the query the sign-in makes a moment later.
     */
    public function ladderHandleFor(int $identityId): ?string
    {
        $handle = $this->cookieHandle();

        if ($handle === null) {
            return null;
        }

        try {
            $id = $this->landlord()->table(KnownBrowser::TABLE)
                ->where('identity_id', $identityId)
                ->where('handle', $handle)
                ->where('last_seen_at', '>=', $this->liveSince())
                ->value('id');
        } catch (Throwable $exception) {
            self::reportClassOnly($exception::class);

            return null;
        }

        return is_int($id) ? (string) $id : null;
    }

    /**
     * Remember this browser for this account, after a completed sign-in.
     *
     * Called only from {@see SignInSession::complete()}, which is the one place a
     * central sign-in finishes. Never from a pending session: the whole point is
     * that this browser got all the way through.
     *
     * A failure is reported and swallowed. The sign-in has already been audited
     * and the person is already signed in; refusing that because a convenience
     * row could not be written would be the wrong trade, and the only cost is
     * that this browser is not remembered yet.
     */
    public function remember(int $identityId): void
    {
        try {
            $handle = $this->cookieHandle();

            if ($handle === null || ! $this->handleIsLive($handle)) {
                // No cookie, a value that is not a handle, or a handle whose rows
                // have all aged out: a fresh one, so a stale value cannot be
                // revived by somebody who kept a copy of it.
                $handle = HandoffCode::freshHandle();
            }

            $this->queueCookie($handle);

            $this->store($identityId, $handle);

            $this->prune($identityId);
        } catch (Throwable $exception) {
            self::reportClassOnly($exception::class);
        }
    }

    /**
     * Every live row id for one account, and then none of them.
     *
     * The two operator commands call this: an account whose password has been
     * changed, or whose factors have been reset, is an account whose previously
     * remembered browsers mean nothing. The ids come back so the caller can clear
     * the ladders those rows keyed, which has to happen after the command's own
     * transaction has committed — Redis is not in it.
     *
     * @return list<string> The row ids, as the strings {@see AttemptCounter} keys
     *                      by.
     */
    public function forget(int $identityId): array
    {
        try {
            $ids = $this->landlord()->table(KnownBrowser::TABLE)
                ->where('identity_id', $identityId)
                ->pluck('id')
                ->all();

            $this->landlord()->table(KnownBrowser::TABLE)
                ->where('identity_id', $identityId)
                ->delete();
        } catch (Throwable $exception) {
            self::reportClassOnly($exception::class);

            return [];
        }

        return array_values(array_filter(array_map(
            // Only a row id this platform wrote, read as the string
            // `AttemptCounter` keys by. Anything else is skipped rather than
            // coerced: a ladder key built from a value nobody recognises is a
            // ladder nothing clears.
            static fn (mixed $id): ?string => is_int($id) ? (string) $id : null,
            $ids,
        ), static fn (?string $id): bool => $id !== null));
    }

    /**
     * Report a failure as one line naming a class, and nothing else.
     *
     * {@see AttemptCounter::reportClassOnly()}'s rule and its reason: `report()`
     * logs the exception object, Laravel's formatter writes its stack trace, and
     * a trace taken underneath {@see VerifyCredentials::verify()} carries the
     * typed email address as a truncated argument (AGENTS.md rule 11). The handle
     * itself is never written either: it is a secret while its rows are live.
     */
    private static function reportClassOnly(string $class): void
    {
        Log::error(sprintf(
            'OTS could not read or write a remembered browser: the landlord database answered with [%s]. The '
            .'sign-in is unaffected; this browser is charged against the shared wait ladder instead.',
            $class,
        ));
    }

    /**
     * The handle this browser presented, or null when it presented none worth
     * looking up.
     *
     * The shape is checked before the database is asked, so a cookie somebody has
     * stuffed with three kilobytes is a cheap null rather than a query.
     */
    private function cookieHandle(): ?string
    {
        $value = ($this->request)()->cookie(self::COOKIE);

        if (! is_string($value) || ! HandoffCode::isHandle($value)) {
            return null;
        }

        return $value;
    }

    /**
     * Whether any account still has a live row for this handle.
     */
    private function handleIsLive(#[SensitiveParameter] string $handle): bool
    {
        return $this->landlord()->table(KnownBrowser::TABLE)
            ->where('handle', $handle)
            ->where('last_seen_at', '>=', $this->liveSince())
            ->exists();
    }

    /**
     * Insert or touch the row for one pair.
     *
     * `upsert` on the unique pair rather than a read and a write, so two tabs
     * finishing a sign-in at once cannot both insert.
     */
    private function store(int $identityId, #[SensitiveParameter] string $handle): void
    {
        $at = date('Y-m-d H:i:s', ($this->now)());

        $this->landlord()->table(KnownBrowser::TABLE)->upsert(
            [[
                'identity_id' => $identityId,
                'handle' => $handle,
                'last_seen_at' => $at,
                'created_at' => $at,
                'updated_at' => $at,
            ]],
            ['identity_id', 'handle'],
            ['last_seen_at' => $at, 'updated_at' => $at],
        );
    }

    /**
     * Keep at most {@see KnownBrowser::MAXIMUM_PER_IDENTITY} rows for one
     * account, newest by `last_seen_at`.
     *
     * The ids to drop are selected first and deleted by id, rather than deleted
     * by an ordered limit: MySQL refuses `DELETE … ORDER BY … LIMIT` with a
     * subquery on the same table, and two statements under no lock are correct
     * here — the worst a race does is leave one extra row, which the next sign-in
     * removes.
     */
    private function prune(int $identityId): void
    {
        $surplus = $this->landlord()->table(KnownBrowser::TABLE)
            ->where('identity_id', $identityId)
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->skip(KnownBrowser::MAXIMUM_PER_IDENTITY)
            ->take(KnownBrowser::MAXIMUM_PER_IDENTITY)
            ->pluck('id')
            ->all();

        if ($surplus === []) {
            return;
        }

        $this->landlord()->table(KnownBrowser::TABLE)->whereIn('id', $surplus)->delete();
    }

    /**
     * Offer the cookie, refreshing its life on every completed sign-in.
     */
    private function queueCookie(#[SensitiveParameter] string $handle): void
    {
        $this->cookies->queue($this->cookies->make(
            name: self::COOKIE,
            value: $handle,
            minutes: self::COOKIE_MINUTES,
            path: '/',
            // Host-only, like the session cookie: a handle offered to a whole
            // domain would be offered to every practice subdomain under it.
            domain: null,
            secure: ($this->secureCookies)(),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        ));
    }

    /**
     * The earliest `last_seen_at` a row may carry and still count.
     */
    private function liveSince(): string
    {
        return date('Y-m-d H:i:s', ($this->now)() - (KnownBrowser::LIFETIME_DAYS * 86400));
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}

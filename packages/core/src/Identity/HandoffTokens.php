<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use SensitiveParameter;
use Throwable;

/**
 * Handoff token rows: written, found and spent (Phase 2 deliverable 3, decision
 * 0024, task T10).
 *
 * This class knows about rows and about hashing, and about nothing else. It does
 * **not** sign anybody in, does not touch a session, does not call the guard and
 * does not know that `Identity\SignInSession` exists — which is what keeps the
 * exchange transaction where decision 0022 section 1 and decision 0024 section
 * 10 put it, in `SignInSession`, with this class supplying the one statement that
 * spends the row.
 *
 * ## Issuing: one transaction, the identity row first
 *
 * {@see issue()} opens a landlord transaction and, inside it, in this order:
 *
 *  1. reads `identities.credential_version` under `FOR UPDATE`, which is the
 *     identity row locked before any token row is read or written — decision
 *     0023 section 6's one lock order across the whole identity path, and at the
 *     same time the number the exchange will compare against;
 *  2. asks {@see HandoffAdmission} again, because legs 1 and 3 of the handoff are
 *     two requests and a practice can be suspended between them;
 *  3. deletes this identity's spent and expired rows (see below);
 *  4. inserts the new row;
 *  5. writes `identity.handoff_issued`.
 *
 * The verifier is hashed **before** the transaction opens, for decision 0023
 * section 6's reason: bcrypt costs about 150 ms at the shipped rounds and no row
 * lock is held across it.
 *
 * The audit entry needs no actor pin: the person is signed in on the central host
 * at this moment, so `Audit\ActorResolver` resolves them from the guard. That is
 * the difference from the exchange entry, and it is deliberate — a pin that was
 * not needed is a pin somebody copies to a place where it is wrong.
 *
 * ## Finding: one SELECT and one comparison, on every path
 *
 * {@see verify()} spends exactly one `SELECT` and exactly one `check()` whatever
 * the answer — no row, an unknown selector, a wrong verifier, a value that is not
 * a token at all — comparing against {@see DummyCredential} when there is no
 * usable row and discarding the answer. Decision 0023 section 2's rule, and the
 * class task T9 built for exactly this.
 *
 * It deliberately does **not** filter on `used_at` or `expires_at`: a spent or
 * expired row still costs the same comparison, and the conditional `UPDATE` in
 * {@see spend()} is what refuses it. Filtering here would make a dead token
 * answer faster than a live one.
 *
 * ## Spending: the database decides
 *
 * {@see spend()} is `UPDATE … WHERE id = ? AND used_at IS NULL AND expires_at >
 * ?` with the affected-row count checked, and it is called **inside the caller's
 * transaction**, next to the audit entry, so that neither lands without the
 * other. A `SELECT` and then an `UPDATE` would let two concurrent POSTs share one
 * token. This is the shape `VerifyTotp::accept()`, `VerifyPasskey::advance()` and
 * `RecoveryCodes::spend()` already use.
 *
 * ## Cleaning up without a scheduler
 *
 * There is no scheduled command and no landlord-row reaper, so dead rows are
 * removed on the write path: every issue deletes **this identity's** spent and
 * expired rows, inside the transaction that is already open and under the lock
 * that is already held. Bounded, indexed on the leading column of the foreign
 * key's index, and it touches nobody else's rows.
 *
 * It loses no audited fact. A token row is a credential, not a record: both
 * facts worth keeping — that a token was issued, and that it was exchanged — are
 * audit entries, append-only and never pruned. What it does cost is that
 * "issued and never used" can no longer be answered from this table once a later
 * issue has swept it; it is answered from the audit log instead, by an
 * `identity.handoff_issued` with no `identity.handoff_exchanged` after it.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class HandoffTokens
{
    /**
     * The audit action a successful issue writes. Public because the tests, the
     * audit viewer (Phase 4) and the documentation all name it.
     */
    public const string AUDIT_ACTION_ISSUED = 'identity.handoff_issued';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * @param  Closure(): int  $now  The clock, as a Unix timestamp, so a test can
     *                               move it.
     */
    public function __construct(
        private WritesAudit $audit,
        private DatabaseManager $databaseManager,
        private Hasher $hasher,
        private DummyCredential $dummy,
        private HandoffAdmission $admission,
        private CredentialVersion $version,
        private HandoffLifetime $lifetime,
        private Closure $now,
    ) {}

    /**
     * Mint a token for this identity and this practice, or refuse.
     *
     * @param  Identity  $identity  Read fresh from the landlord database, and
     *                              resolved from the guard rather than from
     *                              input.
     * @param  Tenant  $tenant  Read fresh from the landlord database, and
     *                          resolved from a membership row rather than from
     *                          input.
     * @param  string  $browserHandle  The handle the practice host minted.
     *                                 Already validated by the caller.
     * @param  int|null  $factorAt  When the second factor passed on the central
     *                              host, carried onto the practice session for
     *                              task T17.
     * @param  string|null  $factorMethod  Which kind of factor passed, never
     *                                     which credential.
     * @param  int|null  $sessionStartedAt  When the **central** sign-in this
     *                                      handoff comes from happened, from the
     *                                      central session's own stamp
     *                                      ({@see SessionLifetime}). Null is
     *                                      refused: see the body.
     * @return string|null The token, to be rendered in exactly one response, or
     *                     null for every refusal.
     */
    public function issue(
        Identity $identity,
        Tenant $tenant,
        #[SensitiveParameter] string $browserHandle,
        ?int $factorAt,
        ?string $factorMethod,
        ?int $sessionStartedAt,
    ): ?string {
        $identityId = $identity->getKey();
        $tenantId = $tenant->getKey();

        if (! is_int($identityId) || ! is_int($tenantId)) {
            return null;
        }

        // The absolute deadline's origin (task T17, decision 0026 section 3). A
        // token has to carry it, or the practice session it opens would have no
        // deadline to be judged against and would be ended on its first request.
        // Unreachable from the screens — a central session with no stamp is ended
        // by `Identity\EnforceSessionLifetime` before it can reach the issue leg —
        // and refused here rather than trusted, in the direction every other
        // missing stamp is refused in.
        if ($sessionStartedAt === null) {
            return null;
        }

        $code = HandoffCode::fresh();

        // Hashed out here, before the transaction: see the class docblock.
        $hash = $this->hasher->make($code->verifier);

        $at = ($this->now)();

        try {
            $written = $this->landlord()->transaction(function () use (
                $identity,
                $tenant,
                $identityId,
                $tenantId,
                $code,
                $hash,
                $browserHandle,
                $factorAt,
                $factorMethod,
                $sessionStartedAt,
                $at,
            ): bool {
                // The identity row first, under FOR UPDATE, and the number the
                // exchange compares against in the same read.
                $version = $this->version->lockedVersion($identityId);

                if ($version === null) {
                    return false;
                }

                if (! $this->admission->permitsIssue($identity, $tenant)) {
                    return false;
                }

                $this->sweep($identityId, $at);

                $this->landlord()->table(HandoffToken::TABLE)->insert([
                    'identity_id' => $identityId,
                    'tenant_id' => $tenantId,
                    'selector' => $code->selector,
                    'token_hash' => $hash,
                    'browser_handle' => $browserHandle,
                    'credential_version' => $version,
                    'factor_at' => $factorAt === null ? null : self::stamp($factorAt),
                    'factor_method' => $factorMethod,
                    'session_started_at' => self::stamp($sessionStartedAt),
                    'expires_at' => self::stamp($at + $this->lifetime->seconds()),
                    'used_at' => null,
                    'created_at' => self::stamp($at),
                    'updated_at' => self::stamp($at),
                ]);

                $this->audit->write(
                    action: self::AUDIT_ACTION_ISSUED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                    tenantId: $tenantId,
                );

                return true;
            });
        } catch (QueryException $exception) {
            // Includes the one-in-a-very-long-time duplicate selector, which is
            // an insert failure answered as the ordinary refusal. The entry is
            // reported as its codes rather than as itself, for the reason
            // `CreateIdentity` gives.
            report(DriverDiagnosis::of($exception));

            return null;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $written ? $code->value() : null;
    }

    /**
     * The row a submitted token names, if the verifier matches it.
     *
     * One `SELECT` and one `check()` on every path; see the class docblock. The
     * row may be spent or expired, and that is {@see spend()}'s to refuse.
     */
    public function verify(#[SensitiveParameter] string $token): ?HandoffToken
    {
        $submitted = HandoffCode::submitted($token);

        $row = $this->rowFor($submitted->selector);

        $stored = $row?->token_hash === '' ? null : $row?->token_hash;

        // The one comparison, on every path. Against the stored hash when there
        // is one, against the dummy when there is not.
        $matches = $this->hasher->check($submitted->verifier, $stored ?? $this->dummy->hash());

        if ($row === null || $stored === null || ! $matches || ! $submitted->isWellFormed()) {
            return null;
        }

        return $row;
    }

    /**
     * Spend one token, or answer false.
     *
     * Call inside a landlord transaction, next to the audit entry.
     */
    public function spend(HandoffToken $row): bool
    {
        $at = self::stamp(($this->now)());

        $affected = $this->landlord()->table(HandoffToken::TABLE)
            ->where('id', $row->getKey())
            ->whereNull('used_at')
            ->where('expires_at', '>', $at)
            ->update(['used_at' => $at, 'updated_at' => $at]);

        return $affected === 1;
    }

    /**
     * Delete this identity's spent and expired rows.
     *
     * Inside the issue transaction and under the identity lock, so it cannot
     * race the insert beside it.
     */
    private function sweep(int $identityId, int $at): void
    {
        $this->landlord()->table(HandoffToken::TABLE)
            ->where('identity_id', $identityId)
            ->where(static function (mixed $query) use ($at): void {
                /** @var Builder $query */
                $query->whereNotNull('used_at')->orWhere('expires_at', '<=', self::stamp($at));
            })
            ->delete();
    }

    /**
     * The row this selector names, or null.
     *
     * Not scoped to an identity, unlike a recovery code's lookup: the token is
     * the thing that names the identity, which is why the selector is unique
     * platform-wide (decision 0024 section 1). An empty selector matches nothing,
     * and the query runs anyway.
     */
    private function rowFor(string $selector): ?HandoffToken
    {
        $row = HandoffToken::where('selector', $selector)->first();

        return $row instanceof HandoffToken ? $row : null;
    }

    /**
     * A Unix timestamp as the string the connection stores.
     */
    private static function stamp(int $at): string
    {
        return date('Y-m-d H:i:s', $at);
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use OpenTibbStack\Core\Console\LandlordMigrations;
use SensitiveParameter;

/**
 * One assertion ceremony, from the body to the counter (Phase 2 deliverable 5,
 * decision 0021, task T13; moved here by task T17 PR B).
 *
 * The parts of an assertion that are the same wherever it is checked: the body
 * size limit, reading the credential id the browser says answered, finding that
 * row **within one identity**, the verification call, and the signature-counter
 * compare-and-swap with its regression check.
 *
 * Everything an assertion differs about between surfaces stays with the caller —
 * which account it belongs to, where the challenge was stored, which credential
 * version it is checked against, what is audited, and what the session is left
 * holding. There are two callers, {@see VerifyPasskey} and
 * {@see ReAuthentication}, and one of each.
 *
 * It is a pure move out of {@see VerifyPasskey}: the code below is that class's
 * `acceptableBody()`, `submittedCredentialId()`, `credentialIdsFor()`,
 * `userHandle()`, the row lookup and `verifyAssertion()` call from `verify()`,
 * and the two statements and the re-read from `advance()` — unchanged in
 * behaviour and in order.
 *
 * ## What it does not do
 *
 * It opens no transaction, takes no lock, compares no credential version and
 * writes no audit entry. {@see advanceCounter()} and {@see regressedAfterSwap()}
 * are called **inside** a transaction the caller opened, after the caller has
 * locked the identity row and compared whatever version it checks (decision 0023
 * section 6), so that the order of the lock and the write is one order and the
 * caller's own.
 *
 * It also never names the WebAuthn library: {@see PasskeyCeremonies} is the one
 * class in OTS that may (decision 0021 section 2), and this answers in
 * {@see PasskeyAssertionOutcome}'s vocabulary.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class PasskeyAssertion
{
    /**
     * How many bytes of request body a ceremony response may carry.
     *
     * An attestation response with `fmt: none` is a few hundred bytes; the worst
     * legitimate case is a 1023-byte credential id plus a COSE key, base64
     * inflated, plus a 64-character label, which is comfortably under 2 KB. Eight
     * kilobytes is four times that and far too small to be a memory lever.
     */
    public const int MAX_RESPONSE_BYTES = 8192;

    public function __construct(
        private PasskeyCeremonies $ceremonies,
        private DatabaseManager $databaseManager,
    ) {}

    /**
     * Whether a response body is small enough to look at.
     */
    public function acceptableBody(#[SensitiveParameter] string $response): bool
    {
        return $response !== '' && strlen($response) <= self::MAX_RESPONSE_BYTES;
    }

    /**
     * The row this response names, within this identity, or null.
     *
     * Scoped to the identity, so a credential belonging to somebody else is an
     * unknown credential here and answers identically. Null when the body carries
     * no readable credential id, which costs no query, exactly as it did before
     * the two steps were one method.
     */
    public function factorFor(int $identityId, #[SensitiveParameter] string $response): ?PasskeyFactor
    {
        $credentialId = $this->submittedCredentialId($response);

        if ($credentialId === null) {
            return null;
        }

        $factor = PasskeyFactor::query()
            ->where('identity_id', $identityId)
            ->where('credential_id', $credentialId)
            ->first();

        return $factor instanceof PasskeyFactor ? $factor : null;
    }

    /**
     * Verify one assertion against the row the caller found.
     */
    public function assert(
        #[SensitiveParameter] string $response,
        #[SensitiveParameter] string $challenge,
        int $identityId,
        PasskeyFactor $factor,
    ): PasskeyAssertionOutcome {
        return $this->ceremonies->verifyAssertion(
            $response,
            $challenge,
            self::userHandle($identityId),
            [
                'credential_id' => $factor->credential_id,
                'public_key' => $factor->public_key,
                'sign_count' => $factor->sign_count,
                'transports' => $factor->transports,
            ],
            $this->credentialIdsFor($identityId),
        );
    }

    /**
     * Advance the signature counter, or answer false.
     *
     * The compare-and-swap is the replay and race guard, in the shape
     * {@see TotpAttempt::advance()} set: the database is the arbiter, so two
     * concurrent POSTs carrying one assertion cannot both pass, and no lock is
     * needed.
     *
     * Two statements rather than one, because a counter of zero cannot be
     * advanced from strictly below. An authenticator that has ever reported a
     * non-zero count can never fall back to the zero branch, which is what keeps
     * the exemption from opening a replay window.
     *
     * Must be called with a landlord transaction already open.
     *
     * @param  string  $at  The timestamp to stamp the row with, formatted by the
     *                      caller so that one ceremony has one time.
     */
    public function advanceCounter(PasskeyFactor $factor, int $signCount, string $at): bool
    {
        $rows = $this->landlord()->table(PasskeyFactor::TABLE)->where('id', $factor->id);

        $affected = $signCount === 0
            ? $rows->where('sign_count', 0)
                ->update(['last_used_at' => $at, 'updated_at' => $at])
            : $rows->where('sign_count', '<', $signCount)
                ->update(['sign_count' => $signCount, 'last_used_at' => $at, 'updated_at' => $at]);

        return $affected === 1;
    }

    /**
     * Whether a swap that affected nothing was a regression the library did not
     * see.
     *
     * It compared against the row as it was before a concurrent request moved it,
     * so a counter that is now at or above what was offered is a regression.
     * Anything else is a lost race, which the caller refuses and audits nowhere.
     */
    public function regressedAfterSwap(PasskeyFactor $factor, int $signCount): bool
    {
        $current = PasskeyFactor::query()->find($factor->id);

        return $current instanceof PasskeyFactor && $signCount > 0 && $current->sign_count >= $signCount;
    }

    /**
     * The raw credential ids this identity holds, in a stable order.
     *
     * @return list<string>
     */
    public function credentialIdsFor(int $identityId): array
    {
        // Through the connection's query builder and sorted in PHP, the shape
        // `RoleGrants::namesFor()` and `TenantSelection` both use: the
        // architecture checks accept the builder, and an id column sorts the
        // same either way.
        $ids = $this->landlord()->table(PasskeyFactor::TABLE)
            ->where('identity_id', $identityId)
            ->orderBy('id')
            ->pluck('credential_id')
            ->all();

        return array_values(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== ''));
    }

    /**
     * The opaque user handle for an identity: its row id, as a decimal string.
     *
     * It is **not** an email address, deliberately: the handle is stored on the
     * authenticator and may be shown by a browser's credential picker, so an
     * address there would be personal data on a device OTS does not control
     * (AGENTS.md rule 11). A row id reveals nothing but that the platform counts.
     */
    public static function userHandle(int $identityId): string
    {
        return (string) $identityId;
    }

    /**
     * The credential id the browser says answered, as raw bytes, or null.
     *
     * Read with `json_decode` and not through the library, because the row has to
     * be found before the library can be given a credential record to check
     * against — and a value read here is used only to look up a row, never
     * trusted for anything else. The signature is what decides.
     */
    private function submittedCredentialId(#[SensitiveParameter] string $response): ?string
    {
        $decoded = json_decode($response, true);

        if (! is_array($decoded)) {
            return null;
        }

        $id = $decoded['rawId'] ?? $decoded['id'] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        // base64url, as the browser sends it.
        $raw = base64_decode(strtr($id, '-_', '+/'), true);

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}

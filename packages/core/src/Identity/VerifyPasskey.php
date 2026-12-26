<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesPasskeys;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use SensitiveParameter;
use Throwable;

/**
 * Passkeys as a second factor (Phase 2 deliverable 5, decisions 0004, 0016 and
 * 0021, task T13).
 *
 * The implementation behind {@see VerifiesPasskeys}. Everything decided here is
 * decided on the server, once: which account a ceremony belongs to, whether it
 * may enrol, what is stored, what is audited, and what the session is left
 * holding. The cryptography is behind {@see PasskeyCeremonies}, which is the only
 * class in OTS that names the library (decision 0021 section 2).
 *
 * ## Which account, and never from input
 *
 * {@see PendingSecondFactor::activeIdentityId()}, and nothing else. No method
 * takes an identity, a credential or a tenant: a caller that could name an
 * account could name somebody else's (AGENTS.md rule 17). A stale pending session
 * answers as no pending session does, because the window is applied there.
 *
 * ## The user handle is the identity id
 *
 * WebAuthn needs an opaque user handle, and this stores the identity's row id as
 * a decimal string. It is **not** an email address, deliberately: the handle is
 * stored on the authenticator and may be shown by a browser's credential picker,
 * so an address there would be personal data on a device OTS does not control
 * (AGENTS.md rule 11). A row id reveals nothing but that the platform counts.
 *
 * The `name` and `displayName` the authenticator shows are the same handle for
 * the same reason. A person signing in with a password already knows which
 * account they are using.
 *
 * ## Enrolment is gated, and the cap is enforced
 *
 * {@see SecondFactorEnrolment::permits()} answers decision 0021 section 6: a
 * factor may be added only by an account that has none, or by a session that has
 * already passed one. The ten-passkey cap
 * ({@see PasskeyFactor::MAXIMUM_PER_IDENTITY}) is enforced here too, because
 * enrolment is reachable from a session that is unthrottled until task T18.
 *
 * ## What is audited
 *
 * `identity.passkey_enrolled` when a credential is stored and
 * `identity.passkey_verified` when an assertion is accepted, both inside the same
 * landlord transaction as the write, so neither lands without the other. A
 * failure fails closed: nothing is written, the counter is not advanced and the
 * session is **not** marked.
 *
 * `identity.passkey_counter_regressed` is the one audited refusal in Phase 2, and
 * it is written only after the signature has verified (decision 0021 section 5).
 * It is bounded in a way a wrong code is not: reaching it needs a valid signature
 * over a live single-use challenge, which needs the credential's private key.
 *
 * **Every other refused ceremony writes nothing**, which is a deliberate
 * omission and not an oversight — the reasoning task T9 and task T12 give, and
 * task T18 owns the bounded failed-attempt record.
 *
 * No credential id, public key, label, challenge or raw response reaches an entry
 * in any column. `subject_id` is the identity's row id and `tenant_id` is null,
 * because an identity belongs to the platform and not to a practice. The actor
 * stays `system`, because nobody is signed in.
 *
 * ## A stale pending session is refused (task T14)
 *
 * Decision 0023 section 7. {@see enrolmentOptions()} compares
 * {@see CredentialVersion} as a plain read, because it stores nothing about the
 * account; {@see store()} and {@see advance()} compare it under a lock on the
 * identity row, inside the transaction that writes. `store()` additionally
 * re-asks the enrolment rule and the ten-passkey cap under that lock, because
 * both are counts another request may have moved, and it discards an unconfirmed
 * time-based enrolment in the same transaction (decision 0023 section 8).
 *
 * In `advance()` a version mismatch is told apart from a compare-and-swap that
 * affected nothing, and that distinction is load bearing: a stale session must
 * never reach `identity.passkey_counter_regressed`, which means a valid signature
 * over a live challenge against a counter that went backwards and which the Phase
 * 4 security dashboard reads as possible cloning.
 *
 * ## Nobody is signed in
 *
 * No `Auth::login()`. An accepted ceremony marks the session
 * ({@see PendingSecondFactor::markSecondFactorVerified()}) with the method
 * `passkey`, and does nothing else.
 *
 * Internal (decision 0014 section 3).
 */
final class VerifyPasskey implements VerifiesPasskeys
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_ENROLLED = 'identity.passkey_enrolled';

    public const string AUDIT_ACTION_VERIFIED = 'identity.passkey_verified';

    public const string AUDIT_ACTION_COUNTER_REGRESSED = 'identity.passkey_counter_regressed';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * What the context says the second factor was, and what the session records
     * as the method.
     */
    public const string SECOND_FACTOR = 'passkey';

    /**
     * What a challenge was issued for. A challenge issued for one is refused for
     * the other (decision 0021 section 5).
     */
    public const string PURPOSE_CREATE = 'create';

    public const string PURPOSE_GET = 'get';

    /**
     * How many bytes of request body a ceremony response may carry.
     *
     * An attestation response with `fmt: none` is a few hundred bytes; the worst
     * legitimate case is a 1023-byte credential id plus a COSE key, base64
     * inflated, plus a 64-character label, which is comfortably under 2 KB. Eight
     * kilobytes is four times that and far too small to be a memory lever.
     */
    public const int MAX_RESPONSE_BYTES = 8192;

    /**
     * How many bytes of challenge are generated.
     */
    private const int CHALLENGE_BYTES = 32;

    /**
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can freeze it.
     */
    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
        private readonly PasskeyCeremonies $ceremonies,
        private readonly PendingSecondFactor $pending,
        private readonly SecondFactorEnrolment $enrolment,
        private readonly CredentialVersion $version,
        private readonly Closure $now,
    ) {}

    public function isEnrolled(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        return $identityId !== null && $this->enrolment->holdsAPasskey($identityId);
    }

    public function enrolmentOptions(): ?string
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null || ! $this->enrolment->permits($identityId)) {
            return null;
        }

        // A plain read, not a locked one: this builds options and stores a
        // challenge, and stores nothing about the account. The acceptance behind
        // it compares the version again under a lock (decision 0023 section 7).
        if (! $this->version->matchesPending()) {
            return null;
        }

        $existing = $this->credentialIdsFor($identityId);

        if (count($existing) >= PasskeyFactor::MAXIMUM_PER_IDENTITY) {
            return null;
        }

        $challenge = $this->issue(self::PURPOSE_CREATE);

        return $this->ceremonies->creationOptions(
            $challenge,
            self::userHandle($identityId),
            self::userHandle($identityId),
            $existing,
        );
    }

    public function confirmEnrolment(#[SensitiveParameter] string $response, string $label): bool
    {
        $identityId = $this->pending->activeIdentityId();

        // The challenge is consumed first and unconditionally, whatever happens
        // next: a challenge left standing after a failed ceremony is a challenge
        // somebody can grind signatures against (decision 0021 section 5).
        $challenge = $this->pending->takePasskeyChallenge(self::PURPOSE_CREATE);

        if ($identityId === null || $challenge === null || ! $this->acceptableBody($response)) {
            return false;
        }

        $checkedLabel = self::acceptableLabel($label);

        if ($checkedLabel === null || ! $this->enrolment->permits($identityId)) {
            return false;
        }

        $existing = $this->credentialIdsFor($identityId);

        if (count($existing) >= PasskeyFactor::MAXIMUM_PER_IDENTITY) {
            return false;
        }

        $credential = $this->ceremonies->verifyRegistration(
            $response,
            $challenge,
            self::userHandle($identityId),
            self::userHandle($identityId),
            $existing,
        );

        if ($credential === null) {
            return false;
        }

        return $this->store($identityId, $credential, $checkedLabel);
    }

    public function requestOptions(): ?string
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            return null;
        }

        $existing = $this->credentialIdsFor($identityId);

        if ($existing === []) {
            return null;
        }

        return $this->ceremonies->requestOptions($this->issue(self::PURPOSE_GET), $existing);
    }

    public function verify(#[SensitiveParameter] string $response): bool
    {
        $identityId = $this->pending->activeIdentityId();

        $challenge = $this->pending->takePasskeyChallenge(self::PURPOSE_GET);

        if ($identityId === null || $challenge === null || ! $this->acceptableBody($response)) {
            return false;
        }

        $credentialId = $this->submittedCredentialId($response);

        if ($credentialId === null) {
            return false;
        }

        // Scoped to this identity, so a credential belonging to somebody else is
        // an unknown credential here and answers identically.
        $factor = PasskeyFactor::query()
            ->where('identity_id', $identityId)
            ->where('credential_id', $credentialId)
            ->first();

        if (! $factor instanceof PasskeyFactor) {
            return false;
        }

        $outcome = $this->ceremonies->verifyAssertion(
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

        if ($outcome->counterRegressed) {
            return $this->auditedRegression($identityId);
        }

        if (! $outcome->accepted) {
            return false;
        }

        return $this->advance($factor, $identityId, $outcome->signCount);
    }

    /**
     * Store a new credential and audit it, in one transaction.
     *
     * @param  array{credential_id: string, public_key: string, sign_count: int, transports: string|null}  $credential
     *
     * @throws SignInUnavailable when the write could not be audited.
     */
    private function store(int $identityId, array $credential, string $label): bool
    {
        try {
            $stored = $this->landlord()->transaction(function () use ($identityId, $credential, $label): bool {
                // The identity row first, before any factor row (decision 0023
                // section 6), and three re-checks under that lock: a session
                // opened before the account's credentials changed may not store a
                // credential; two sessions must not both store a "first" factor
                // of different kinds; and the cap is a count that another request
                // may have moved since `confirmEnrolment()` read it.
                if (! $this->version->matchesPendingLocked($identityId)) {
                    return false;
                }

                if (! $this->enrolment->permits($identityId)) {
                    return false;
                }

                if (count($this->credentialIdsFor($identityId)) >= PasskeyFactor::MAXIMUM_PER_IDENTITY) {
                    return false;
                }

                // An abandoned time-based setup is thrown away here, in the same
                // transaction (decision 0023 section 8). Otherwise somebody
                // holding only the password could finish that setup after this
                // passkey had protected the account — the unconfirmed-row
                // exemption turned into a bypass. A **confirmed** row is left
                // alone: that is a working second factor, and removing one is the
                // operator reset's job.
                $this->discardUnconfirmedTotp($identityId);

                $factor = new PasskeyFactor;

                // key_ref before label, because EncryptedText reads the reference
                // out of the attributes it is handed and forceFill() assigns in
                // order (decision 0016). Null is the application encrypter's key
                // until Phase 3 deliverable 1.
                $factor->forceFill([
                    'identity_id' => $identityId,
                    'key_ref' => null,
                    'label' => $label,
                    'credential_id' => $credential['credential_id'],
                    'public_key' => $credential['public_key'],
                    'sign_count' => $credential['sign_count'],
                    'transports' => $credential['transports'],
                ]);

                $factor->save();

                $this->audit->write(
                    action: self::AUDIT_ACTION_ENROLLED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                    context: ['second_factor' => self::SECOND_FACTOR],
                );

                return true;
            });
        } catch (QueryException $exception) {
            // A duplicate credential id lands here too: the unique index is what
            // makes one credential belong to one account platform-wide, and a
            // second registration of the same credential is refused by the
            // database rather than by a check this code could get wrong. The
            // exception is reported as its codes, for the reason CreateIdentity
            // gives, and never with the credential in the message.
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }

        if (! $stored) {
            // One of the three re-checks refused. Nothing was written, nothing is
            // audited and the session is not marked.
            return false;
        }

        // After the transaction has committed, not inside it: a session write is
        // not part of a database transaction, and rolling one back would leave
        // the mark standing for a write that did not happen.
        $this->pending->markSecondFactorVerified(self::SECOND_FACTOR);

        return true;
    }

    /**
     * Throw away an unconfirmed time-based enrolment, and audit it.
     *
     * Called with the transaction open and the identity row already locked. The
     * affected-row count decides whether anything is audited, so an account that
     * never started an authenticator setup gains no entry.
     *
     * The actor stays `system`: this is written from a pending session, and
     * decision 0022 section 3 keeps the account out of the actor column until the
     * sign-in itself. `ots:set-identity-password` writes the same action under the
     * console actor.
     */
    private function discardUnconfirmedTotp(int $identityId): void
    {
        $discarded = $this->landlord()->table(TotpFactor::TABLE)
            ->where('identity_id', $identityId)
            ->whereNull('confirmed_at')
            ->delete();

        if ($discarded < 1) {
            return;
        }

        $this->audit->write(
            action: VerifyTotp::AUDIT_ACTION_ENROLMENT_DISCARDED,
            subjectType: self::AUDIT_SUBJECT,
            subjectId: (string) $identityId,
            context: ['second_factor' => VerifyTotp::SECOND_FACTOR],
        );
    }

    /**
     * Advance the signature counter and audit the sign-in, in one transaction.
     *
     * The compare-and-swap is the replay and race guard, in the shape
     * `VerifyTotp::accept()` set: the database is the arbiter, so two concurrent
     * POSTs carrying one assertion cannot both pass, and no lock is needed.
     *
     * Two statements rather than one, because a counter of zero cannot be
     * advanced from strictly below. An authenticator that has ever reported a
     * non-zero count can never fall back to the zero branch, which is what keeps
     * the exemption from opening a replay window.
     *
     * @throws SignInUnavailable
     */
    private function advance(PasskeyFactor $factor, int $identityId, int $signCount): bool
    {
        $at = date('Y-m-d H:i:s', ($this->now)());

        try {
            $accepted = $this->landlord()->transaction(
                function () use ($factor, $identityId, $signCount, $at): ?bool {
                    // The identity row first, before the factor row (decision
                    // 0023 section 6). **Null, not false**: a stale session is
                    // not a counter regression and must not reach the audited
                    // refusal below — reaching that one means a valid signature
                    // over a live challenge against a counter that went
                    // backwards, which is possible credential cloning, and the
                    // Phase 4 security dashboard reads it that way.
                    if (! $this->version->matchesPendingLocked($identityId)) {
                        return null;
                    }

                    $rows = $this->landlord()->table(PasskeyFactor::TABLE)->where('id', $factor->id);

                    $affected = $signCount === 0
                        ? $rows->where('sign_count', 0)
                            ->update(['last_used_at' => $at, 'updated_at' => $at])
                        : $rows->where('sign_count', '<', $signCount)
                            ->update(['sign_count' => $signCount, 'last_used_at' => $at, 'updated_at' => $at]);

                    if ($affected !== 1) {
                        return false;
                    }

                    $this->audit->write(
                        action: self::AUDIT_ACTION_VERIFIED,
                        subjectType: self::AUDIT_SUBJECT,
                        subjectId: (string) $identityId,
                        context: ['second_factor' => self::SECOND_FACTOR],
                    );

                    return true;
                },
            );
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }

        if ($accepted === null) {
            // The credential version no longer matches. Refused like any other
            // refusal, with nothing written and nothing audited.
            return false;
        }

        if ($accepted) {
            $this->pending->markSecondFactorVerified(self::SECOND_FACTOR);

            return true;
        }

        // The swap affected nothing. Re-read once: a counter that is now at or
        // above what was offered is a regression the library did not see, because
        // it compared against the row as it was before a concurrent request moved
        // it. Anything else is a lost race, which is refused and audited nowhere.
        $current = PasskeyFactor::query()->find($factor->id);

        if ($current instanceof PasskeyFactor && $signCount > 0 && $current->sign_count >= $signCount) {
            return $this->auditedRegression($identityId);
        }

        return false;
    }

    /**
     * Record a counter regression and refuse.
     *
     * The one audited refusal in Phase 2. It always answers false; the return
     * type exists so a caller reads `return $this->auditedRegression(...)` and
     * cannot forget to refuse.
     */
    private function auditedRegression(int $identityId): bool
    {
        try {
            $this->audit->write(
                action: self::AUDIT_ACTION_COUNTER_REGRESSED,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: (string) $identityId,
                context: ['second_factor' => self::SECOND_FACTOR],
            );
        } catch (QueryException $exception) {
            // The ceremony is refused either way, so an unwritable audit log does
            // not change the answer; it is reported and not raised, because
            // raising it would turn a refused sign-in into a 503 that says the
            // platform is down.
            report(DriverDiagnosis::of($exception));
        } catch (Throwable $exception) {
            report($exception);
        }

        return false;
    }

    /**
     * Issue a fresh challenge for one purpose and store it.
     */
    private function issue(string $purpose): string
    {
        // random_bytes is the CSPRNG. The banned generators are rand(), mt_rand()
        // and uniqid() (phpstan-disallowed.neon).
        $challenge = random_bytes(self::CHALLENGE_BYTES);

        $this->pending->issuePasskeyChallenge($challenge, $purpose);

        return $challenge;
    }

    /**
     * The raw credential ids this identity holds, in a stable order.
     *
     * @return list<string>
     */
    private function credentialIdsFor(int $identityId): array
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

    /**
     * Whether a response body is small enough to look at.
     */
    private function acceptableBody(#[SensitiveParameter] string $response): bool
    {
        return $response !== '' && strlen($response) <= self::MAX_RESPONSE_BYTES;
    }

    /**
     * The label, if it is one, or null.
     *
     * Valid UTF-8, no control characters, 1 to 64 characters measured with
     * `mb_strlen` so a non-Latin script gets the same allowance (decision 0021
     * section 4). A refused label answers like any other failure, and the value
     * never reaches a message.
     */
    private static function acceptableLabel(string $label): ?string
    {
        $trimmed = trim($label);

        if ($trimmed === '' || ! mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') > PasskeyFactor::LABEL_MAX_LENGTH) {
            return null;
        }

        // C0, C1 and DEL. A label is one line somebody typed, and a control
        // character in it is either a paste accident or an attempt at a log
        // injection on a value this platform treats as personal data.
        return preg_match('/[\p{Cc}]/u', $trimmed) === 1 ? null : $trimmed;
    }

    /**
     * The opaque user handle for an identity: its row id, as a decimal string.
     */
    private static function userHandle(int $identityId): string
    {
        return (string) $identityId;
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}

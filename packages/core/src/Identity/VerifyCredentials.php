<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Models\Landlord\Identity;
use SensitiveParameter;
use Throwable;

/**
 * Checks one typed credential on the central host (Phase 2 deliverable 3,
 * decisions 0004, 0016 and 0017, task T9).
 *
 * The implementation behind
 * {@see VerifiesCredentials}, which is the only
 * part of this an application may name. Everything decided here is decided on
 * the server, once: which account types may sign in, how long a refusal takes,
 * what is audited, and what the session is left holding.
 *
 * ## Five refusals, one answer, one hash
 *
 * An address no account holds, a wrong password, an account whose password is
 * still null, a stored value that is not a bcrypt hash at all, and an account
 * type that may not sign in. The caller is told `false` and nothing else, and
 * the screen renders one sentence for all of them (see the contract for why a
 * reason must not travel).
 *
 * Every one of them costs **exactly one** `check()`:
 *
 *  - a real hash is compared when there is a usable one;
 *  - {@see DummyCredential} is compared when there is not, and the answer is
 *    discarded.
 *
 * The account type is read **after** the comparison, deliberately. Refusing a
 * patient account before hashing would make it answer faster than a practice
 * account, which is the same oracle wearing a different hat.
 *
 * The address is folded and checked by {@see EmailAddressInput} before the
 * lookup, and a refusal there — blank, bad encoding, whitespace, too long, not
 * an address — **still pays the dummy hash**, because otherwise "that was not
 * even an address" is distinguishable by timing from "no account holds it".
 *
 * ## Every attempt is charged, and a sixth one waits
 *
 * From task T18 the attempt is charged against a wait ladder before the
 * comparison, through {@see LoginGuard}. Three things about that are load
 * bearing:
 *
 *  - the ladder is keyed by `Encryption\AddressPseudonym`, so an address that
 *    holds no account is charged exactly as one that does. There is one code
 *    path, and it is asked before any row is read;
 *  - the charge happens whether the password turns out to be right or wrong, and
 *    there is no refund. Only a **completed** sign-in clears the ladder, and only
 *    the ladder it went through. Without that, somebody holding a password could
 *    write `identity.password_verified` rows without limit by never pressing
 *    Continue;
 *  - a browser that has completed a sign-in for this account before is charged
 *    against a ladder of its own ({@see KnownBrowsers}), so a stranger filling the
 *    shared ladder cannot keep the owner's own machine out.
 *
 * A wait in force throws {@see LoginThrottled} before the hash, so a refused
 * attempt costs nothing and changes nothing.
 *
 * ## A stored value that is not a hash
 *
 * `identities.password` is a plain column with no check constraint, so a hand
 * edit, a restored backup or a future bad writer can leave a literal string
 * there. `BcryptHasher::check()` **throws** on one when
 * `hashing.bcrypt.verify` is true, which would be a 500 on the sign-in screen
 * for an account somebody could pick. So the stored value is read through the
 * hasher's own `info()` first, and anything it does not recognise is treated as
 * no credential at all: the dummy is compared instead and the sign-in is
 * refused like any other.
 *
 * ## Nobody is signed in by this class
 *
 * It does not call the guard, and may not: decision 0022 section 1 gives that to
 * {@see SignInSession} alone. See {@see PendingSecondFactor}: an accepted
 * password leaves the session holding "password verified, second factor
 * pending", which no route accepts but the second-factor screens, so MFA cannot
 * be skipped.
 *
 * ## What is audited
 *
 * `identity.password_verified` on success; the sign-out entry belongs to
 * {@see SignInSession} from task T14, with the rest of sign-out.
 * **A refused attempt still writes nothing of its own**, which is a deliberate
 * omission and not an oversight: decision 0007 does not require auditing a
 * refusal and `AGENTS.md` rule 18 lists a login rather than a refused one, while
 * an unauthenticated POST that appends to an append-only table — with no way to
 * prune it by design — is an unbounded growth path reachable by anyone who can
 * reach this host. Task T18 wrote the bounded record it owed, and the bound is
 * the shape rather than a limit applied afterwards: {@see LoginGuard} writes one
 * entry when a wait **starts or grows**, never one per attempt, and none at all
 * for an address that holds no account.
 *
 * No address reaches an entry, in any column, encrypted or plain: `subject_id`
 * is the row id and `tenant_id` is null, because an identity belongs to the
 * platform and not to a practice. **The actor stays `system`**, and task T14
 * left it that way on purpose: a correct password alone does not prove the
 * person at the keyboard, `subject_id` already names the identity, and the one
 * place an account becomes an audit actor is the sign-in itself (decision 0022
 * section 3).
 *
 * **The audit write can fail the sign-in.** It is attempted before the pending
 * state is stored, so a landlord database that cannot be written leaves the
 * session untouched and the person is told the platform is unavailable
 * ({@see SignInUnavailable}) rather than that their details were wrong.
 *
 * Internal (decision 0014 section 3).
 */
final class VerifyCredentials implements VerifiesCredentials
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_VERIFIED = 'identity.password_verified';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * What the context says about the second factor.
     *
     * A fixed slug, so that the day task T14 writes a different one the two are
     * told apart in the log rather than inferred from a missing key.
     */
    public const string SECOND_FACTOR_PENDING = 'pending';

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly Hasher $hasher,
        private readonly DummyCredential $dummy,
        private readonly PendingSecondFactor $pending,
        private readonly MaySignIn $maySignIn,
        private readonly SignInSession $session,
        private readonly LoginGuard $guard,
        private readonly KnownBrowsers $browsers,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @throws SignInUnavailable when the sign-in could not be audited, in which
     *                           case nothing was stored.
     * @throws LoginThrottled when a wait is in force, in which case nothing was
     *                        read, nothing was compared and nothing was charged.
     * @throws LoginLimitUnavailable when the attempt could not be counted, which
     *                               fails closed as a 503.
     */
    public function verify(
        #[SensitiveParameter] string $email,
        #[SensitiveParameter] string $password,
    ): bool {
        $input = EmailAddressInput::of($email);

        // The handle this attempt is charged against, derived **before** anything
        // is read from the database. An address that holds no account has no
        // identity id to be keyed by and must still be keyed, or a wait would
        // apply to real accounts and not to guesses — which is the difference a
        // stranger would read off the response. A refused address shares one fixed
        // handle; see `LoginGuard::pseudonymFor()`.
        $pseudonym = $this->guard->pseudonymFor($input->isAcceptable() ? $input->address : null);

        $identity = $input->isAcceptable() ? $this->identityFor($input->address) : null;

        // Charged before the comparison and never refunded (decision 0027): a
        // correct password that never finishes is still an attempt, and without
        // charging it somebody holding a password could write
        // `identity.password_verified` rows without limit. Only a completed
        // sign-in clears the ladder, and only the one it went through.
        //
        // Two indexed `SELECT`s happen before this and that is deliberate: the
        // rule is that a refused attempt reaches no bcrypt comparison, no HMAC
        // over a shared secret, no signature check and no row lock, and a
        // primary-key or unique-index read is none of those.
        $ladder = $this->guard->chargePassword(
            $pseudonym,
            $identity?->id,
            $identity instanceof Identity ? $this->browsers->ladderHandleFor($identity->id) : null,
        );

        $stored = $this->usableHash($identity);

        // The one comparison, on every path. Against the real hash when there
        // is one, against the dummy when there is not.
        $matches = $this->hasher->check($password, $stored ?? $this->dummy->hash());

        if ($stored === null || ! $matches) {
            return false;
        }

        // After the hash, deliberately: see the class docblock.
        if (! $identity instanceof Identity || ! $this->maySignIn->permits($identity)) {
            return false;
        }

        $this->audited($identity);

        // The ladder travels with the pending state, so that pressing Continue
        // clears the one this sign-in was charged against and no other: a browser
        // with its own allowance must not clear the shared ladder, and the shared
        // one must not clear a browser's.
        $this->pending->begin($identity, $ladder);

        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Delegated whole to {@see SignInSession}, which owns the guard (decision
     * 0022 section 1). Task T9 ended the pending session here and audited it
     * here, which was the whole of sign-out while nothing could be signed in.
     * From task T14 a sign-out may have to clear the guard, has to end the
     * session before it touches the guard, and carries the account as its actor
     * when there was one — all three of which are that class's job, and none of
     * which may be done in two places.
     *
     * The method stays on this contract because that is where an application
     * found it, and because a sign-out is the end of the thing this class
     * begins.
     */
    public function signOut(): void
    {
        $this->session->signOut();
    }

    /**
     * {@inheritDoc}
     */
    public function signOutEverywhere(): bool
    {
        return $this->session->signOutEverywhere();
    }

    /**
     * The identity that holds this address, or null.
     *
     * The address arrives already folded by the one normalisation (decision
     * 0017), and a refused one never reaches here at all: `forEmail` would
     * otherwise look up whatever was typed. Null covers every cause, because the
     * caller does the same thing with all of them.
     *
     * @param  string  $address  A folded, accepted address from
     *                           {@see EmailAddressInput}.
     */
    private function identityFor(#[SensitiveParameter] string $address): ?Identity
    {
        $identity = Identity::forEmail($address)->first();

        return $identity instanceof Identity ? $identity : null;
    }

    /**
     * The stored hash, when there is one this platform can compare against.
     *
     * Null for a missing identity, for a null password and for a stored value
     * the hasher does not recognise — all three mean the same thing to the
     * caller, which is that there is no credential here.
     */
    private function usableHash(?Identity $identity): ?string
    {
        if (! $identity instanceof Identity) {
            return null;
        }

        $stored = $identity->password;

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        // Through the hasher's own reader, not a pattern of ours: `check()` is
        // what will be handed this value, and `info()` is how it describes what
        // it would accept.
        return $this->hasher->info($stored)['algo'] === null ? null : $stored;
    }

    /**
     * Record the accepted password, or refuse the sign-in.
     *
     * Before the pending state is stored, so a failure leaves the session
     * exactly as it was. `writeTolerantly()` is deliberately not used: that
     * allowlist is `ots:migrate-landlord` alone and
     * `TolerantAuditWriteAllowlistTest` fails if a second caller appears.
     *
     * @throws SignInUnavailable
     */
    private function audited(Identity $identity): void
    {
        try {
            $this->audit->write(
                action: self::AUDIT_ACTION_VERIFIED,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: (string) $identity->id,
                context: ['second_factor' => self::SECOND_FACTOR_PENDING],
            );
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }
    }
}

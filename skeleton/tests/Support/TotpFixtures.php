<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * The fixtures the second-factor tests share (Phase 2 deliverable 5, task T12).
 *
 * A trait rather than Pest helper functions, because Pest's `function` helpers
 * are declared globally for the whole suite: six files each needing "an identity
 * that has signed in and is waiting for a code" would otherwise be six
 * differently-named copies of the same four lines, or one fatal redeclaration.
 *
 * The password here is a committed fixture and is a credential for nothing: it
 * protects accounts that exist for one test inside one rolled-back transaction,
 * and the addresses are under a reserved example domain (AGENTS.md rule 11).
 */
trait TotpFixtures
{
    /**
     * The password every fixture identity gets.
     */
    protected const string PASSWORD = 'correct horse battery';

    /**
     * The central host the sign-in screens answer on.
     */
    protected const string HOST = 'http://ots.test';

    /**
     * One identity with a password set the way an operator sets one.
     */
    protected function totpIdentity(
        string $local = 'totp',
        AccountType $type = AccountType::PracticeUser,
    ): Identity {
        $identity = app(CreateIdentity::class)->create($local.'@example.invalid', $type);

        app(SetIdentityPassword::class)->set((int) $identity->id, self::PASSWORD);

        return $identity;
    }

    /**
     * Sign a fixture identity in as far as task T9 goes: password accepted,
     * second factor pending.
     *
     * Through the real screen and not by writing the session by hand, because
     * what the session holds is the thing under test.
     */
    protected function totpSignIn(string $local = 'totp'): void
    {
        $this->post(self::HOST.'/sign-in', [
            'email' => $local.'@example.invalid',
            'password' => self::PASSWORD,
        ]);
    }

    /**
     * An identity that has signed in and holds no factor yet.
     */
    protected function totpPendingIdentity(
        string $local = 'totp',
        AccountType $type = AccountType::PracticeUser,
    ): Identity {
        $identity = $this->totpIdentity($local, $type);

        $this->totpSignIn($local);

        return $identity;
    }

    /**
     * The factor row for an identity, read fresh.
     */
    protected function totpFactor(int $identityId): ?TotpFactor
    {
        $factor = TotpFactor::query()->where('identity_id', $identityId)->first();

        return $factor instanceof TotpFactor ? $factor : null;
    }

    /**
     * The stored secret for an identity, decrypted through the cast.
     */
    protected function totpSecret(int $identityId): string
    {
        $secret = $this->totpFactor($identityId)?->secret;

        return is_string($secret) ? $secret : '';
    }

    /**
     * The step "now" falls in, read from the framework clock.
     *
     * Carbon's clock and not `time()`, which is the whole point: `travelTo()`
     * moves Carbon and leaves `time()` where it was, so a fixture built on
     * `time()` would generate codes for a different moment than the one the
     * service under test is looking at.
     */
    protected function totpStep(): int
    {
        return app(Totp::class)->step(now()->getTimestamp());
    }

    /**
     * The code this secret produces now, or this many steps either side of now.
     *
     * Through the real generator, which the RFC vectors in
     * `packages/core/tests/Unit/TotpTest.php` prove.
     */
    protected function totpCode(string $secret, int $offset = 0): string
    {
        return app(Totp::class)->codeFor($secret, $this->totpStep() + $offset);
    }

    /**
     * An identity signed in, enrolled and confirmed, with its secret returned.
     *
     * Through the real screens from end to end, so that a test about verifying a
     * code is standing on an enrolment that really happened.
     */
    protected function totpEnrolled(
        string $local = 'totp',
        AccountType $type = AccountType::PracticeUser,
    ): array {
        $identity = $this->totpPendingIdentity($local, $type);

        $this->get(self::HOST.'/sign-in/totp/enrol');

        $secret = $this->totpSecret((int) $identity->id);

        $this->post(self::HOST.'/sign-in/totp/enrol', ['code' => $this->totpCode($secret)]);

        return [$identity, $secret];
    }

    /**
     * An identity signed in all the way through (task T14).
     *
     * The enrolment above already marks the session as having passed a factor,
     * which is exactly the state the Continue step acts on, so this is the
     * shortest honest route to a signed-in browser: every request is the real
     * one, and the guard is called by the only class allowed to call it.
     *
     * @return array{0: Identity, 1: string} The identity and its secret, so a
     *                                       caller can sign in again later.
     */
    protected function totpSignedIn(
        string $local = 'totp',
        AccountType $type = AccountType::PracticeUser,
    ): array {
        [$identity, $secret] = $this->totpEnrolled($local, $type);

        // Task T14, decision 0023 section 4: a sign-in is not completed while the
        // identity holds no unused recovery code, so the set is created here —
        // through the real POST, which is the only thing that can create one.
        // Without it this helper would be asserting that a sign-in completes in a
        // state the server refuses, which is a fixture exercising a path
        // production never takes.
        $this->post(self::HOST.'/sign-in/recovery-codes');

        $this->post(self::HOST.'/sign-in/continue');

        return [$identity, $secret];
    }

    /**
     * The codes an identity holds, unused, as rows.
     *
     * @return list<RecoveryCodeFactor>
     */
    protected function recoveryRows(int $identityId): array
    {
        return RecoveryCodeFactor::query()
            ->where('identity_id', $identityId)
            ->orderBy('id')
            ->get()
            ->all();
    }
}

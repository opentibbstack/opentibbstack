<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\ReAuthenticates;
use OpenTibbStack\Core\Contracts\VerifiesPasskeys;
use OpenTibbStack\Core\Identity\PasskeyAssertion;
use OpenTibbStack\Core\Identity\PasskeyCeremonies;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\ReAuthentication;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\RequirePasskeys;
use OpenTibbStack\Core\Identity\SecondFactorLanding;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Tenancy\CentralHosts;

/**
 * The fixtures the passkey tests share (Phase 2 deliverable 5, task T13).
 *
 * A trait rather than Pest helper functions, for the reason {@see TotpFixtures}
 * gives: Pest declares `function` helpers globally for the whole suite, so nine
 * files each needing "a pending session on the canonical host with passkeys on"
 * would be nine differently-named copies of the same lines.
 *
 * It builds on {@see TotpFixtures} rather than repeating it: a passkey is a
 * second factor on top of the same pending state task T9 ships, so every passkey
 * test starts with a password.
 */
trait PasskeyFixtures
{
    /**
     * The canonical central host the suite runs passkey ceremonies on.
     *
     * A reserved label (`auth`), one below the tenant domain space, so
     * `CentralHosts` accepts it and no practice can hold it. It is **not** the
     * tenant domain space, which is what `PasskeyScope` refuses.
     */
    protected const string PASSKEY_HOST = 'auth.ots.test';

    /**
     * The origin every ceremony is checked against: https and no port.
     */
    protected const string PASSKEY_ORIGIN = 'https://auth.ots.test';

    /**
     * Switch passkeys on and make the canonical central host one a ceremony can
     * run on.
     *
     * Configuration is set rather than the environment, because the boot refusals
     * have already run by the time a test body executes: what is under test here
     * is the request path, and `PasskeyScopeTest` covers the boot path with no
     * application at all.
     *
     * The central hosts list puts the passkey host **first**, which is what makes
     * it canonical, and keeps the tenant domain space second so the existing
     * sign-in tests still have a central host to answer on.
     */
    protected function enablePasskeys(bool $enabled = true): void
    {
        config([
            'ots.passkeys' => $enabled,
            'ots.central_hosts' => self::PASSKEY_HOST.','.config('ots.central_domain'),
        ]);

        // The hosts are a singleton built from configuration, and the landing
        // decision and the ceremonies all read it, so it has to be rebuilt after
        // the value changes.
        foreach ([
            CentralHosts::class,
            SecondFactorLanding::class,
            ChoosesSecondFactor::class,
            PasskeyCeremonies::class,
            // The shared half of an assertion (task T17 PR B). It holds the
            // ceremonies, and the two services below hold it, so forgetting only
            // them would rebuild them around a stale relying party.
            PasskeyAssertion::class,
            VerifyPasskey::class,
            VerifiesPasskeys::class,
            RequirePasskeys::class,
            ReAuthentication::class,
            ReAuthenticates::class,
        ] as $singleton) {
            $this->app->forgetInstance($singleton);
        }
    }

    /**
     * The challenge this session is currently holding, raw.
     *
     * Read from the session rather than from a response, because the page carries
     * it base64url-encoded inside a JSON block and a test that parsed the page
     * would be testing the template.
     */
    protected function passkeyChallenge(): string
    {
        $stored = session()->get(PendingSecondFactor::PASSKEY_CHALLENGE_KEY);

        if (! is_string($stored)) {
            return '';
        }

        $raw = base64_decode($stored, true);

        return is_string($raw) ? $raw : '';
    }

    /**
     * What the session says the challenge was issued for.
     */
    protected function passkeyChallengePurpose(): ?string
    {
        $purpose = session()->get(PendingSecondFactor::PASSKEY_CHALLENGE_PURPOSE_KEY);

        return is_string($purpose) ? $purpose : null;
    }

    /**
     * The re-authentication challenge this session is holding, raw (task T17
     * PR B).
     *
     * A different key from {@see passkeyChallenge()}, which is the whole point:
     * the two vocabularies are what keep a sign-in challenge from satisfying a
     * confirmation and the reverse.
     */
    protected function recentChallenge(): string
    {
        $stored = session()->get(RecentFactor::CHALLENGE_KEY);

        if (! is_string($stored)) {
            return '';
        }

        $raw = base64_decode($stored, true);

        return is_string($raw) ? $raw : '';
    }

    /**
     * The credential rows an identity holds.
     *
     * @return list<PasskeyFactor>
     */
    protected function passkeys(int $identityId): array
    {
        return PasskeyFactor::query()->where('identity_id', $identityId)->get()->all();
    }

    /**
     * Sign in as far as the pending state, on the canonical passkey host.
     */
    protected function passkeySignIn(string $local = 'totp'): void
    {
        $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
            'email' => $local.'@example.invalid',
            'password' => self::PASSWORD,
        ]);
    }

    /**
     * One assertion at a given counter, from a fresh pending session.
     *
     * A trait method rather than a Pest helper function, because a function
     * cannot read this trait's protected constants.
     */
    protected function passkeyAssert(
        int $identityId,
        PasskeyAuthenticator $authenticator,
        int $signCount,
        string $local = 'totp',
    ): TestResponse {
        $this->post(self::PASSKEY_ORIGIN.'/sign-out');
        $this->passkeySignIn($local);
        $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

        return $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
            'response' => $authenticator->assert(
                $this->passkeyChallenge(),
                self::PASSKEY_HOST,
                self::PASSKEY_ORIGIN,
                signCount: $signCount,
                userHandle: (string) $identityId,
            ),
        ]);
    }

    /**
     * An identity with one registered passkey, and the authenticator that holds
     * it.
     *
     * Through the real screens from end to end, so a test about using a passkey
     * stands on a registration that really happened.
     *
     * @return array{0: int, 1: PasskeyAuthenticator}
     */
    protected function passkeyEnrolled(string $local = 'totp', string $label = 'Test key'): array
    {
        $identity = $this->totpIdentity($local);

        $this->passkeySignIn($local);

        $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

        $authenticator = PasskeyAuthenticator::create();

        $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
            'label' => $label,
            'response' => $authenticator->register(
                $this->passkeyChallenge(),
                self::PASSKEY_HOST,
                self::PASSKEY_ORIGIN,
            ),
        ])->assertOk();

        return [(int) $identity->id, $authenticator];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Hashing\HashManager;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\CompletesSignIn;
use OpenTibbStack\Core\Contracts\HandsOffToTenant;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes;
use OpenTibbStack\Core\Identity\DummyCredential;
use OpenTibbStack\Core\Identity\HandoffTokens;
use OpenTibbStack\Core\Identity\RecoveryCodes;
use OpenTibbStack\Core\Identity\SecondFactorLanding;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\TenantHandoff;
use OpenTibbStack\Core\Identity\VerifyCredentials;

/**
 * Counts what a sign-in really spends on hashing (Phase 2 task T9).
 *
 * The enumeration promise is that every refusal costs **exactly one**
 * comparison, whatever the cause, so that an address no account holds cannot be
 * told from a wrong password by how long the answer took. That is a property of
 * the number of hash operations, and this trait is how a test reads it.
 *
 * ## Why not Hash::spy()
 *
 * Two reasons, both measured rather than guessed.
 *
 *  - A spy answers `info()` with null, and the sign-in path reads
 *    `info($stored)['algo']` to decide whether a stored value is a hash at all.
 *    Indexing null is a TypeError, so the spy would crash the very path it was
 *    brought in to watch.
 *  - `Hash::spy()` swaps the facade root. `VerifyCredentials` is a singleton
 *    that is handed its hasher when it is constructed, so whether the spy is
 *    seen at all depends on whether anything had resolved the service first —
 *    which is a test that passes or fails for a reason that has nothing to do
 *    with the code under test.
 *
 * A decorator in front of the real hasher has neither problem: every call
 * behaves exactly as it would in production, and the count is of real work.
 */
trait CountsHashOperations
{
    /**
     * Put a counting hasher in front of the real one, for everything the sign-in
     * path resolves.
     *
     * The singletons that were handed the real hasher are forgotten, so the next
     * resolution takes the decorator. Call this before the request under test.
     */
    protected function countHashOperations(): Hasher
    {
        $real = $this->app->make(HashManager::class);

        $counting = new class($real) implements Hasher
        {
            public int $makes = 0;

            public int $checks = 0;

            public function __construct(private readonly Hasher $inner) {}

            public function info($hashedValue)
            {
                return $this->inner->info($hashedValue);
            }

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                $this->makes++;

                return $this->inner->make($value, $options);
            }

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                $this->checks++;

                return $this->inner->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->inner->needsRehash($hashedValue, $options);
            }
        };

        // On `hash` and not on HashManager::class: the class name is an alias
        // for `hash` in the container's own alias map, so make(HashManager::class)
        // resolves the `hash` singleton and an instance registered under the
        // class name would never be reached.
        $this->app->instance('hash', $counting);

        // The sign-in service and the dummy hash were both handed the real
        // hasher when they were built, and both are singletons. From task T14 the
        // recovery-code service is a third: it compares one code with the same
        // hasher and against the same dummy, and `RecoveryCodeCostTest` reads the
        // count through this decorator.
        $this->app->forgetInstance(DummyCredential::class);
        $this->app->forgetInstance(VerifyCredentials::class);
        $this->app->forgetInstance(VerifiesCredentials::class);
        $this->app->forgetInstance(RecoveryCodes::class);
        $this->app->forgetInstance(VerifiesRecoveryCodes::class);
        // SignInSession holds RecoveryCodes, and SecondFactorLanding holds it
        // too, so both have to take the rebuilt one or two services would be
        // counting against two hashers.
        $this->app->forgetInstance(SignInSession::class);
        $this->app->forgetInstance(CompletesSignIn::class);
        $this->app->forgetInstance(SecondFactorLanding::class);
        $this->app->forgetInstance(ChoosesSecondFactor::class);
        // From task T10 the handoff is a fourth: it hashes one verifier when a
        // token is issued and compares one when a token is presented, against
        // the same dummy. SignInSession and TenantHandoff both hold it, so all
        // four have to take the rebuilt one.
        $this->app->forgetInstance(HandoffTokens::class);
        $this->app->forgetInstance(TenantHandoff::class);
        $this->app->forgetInstance(HandsOffToTenant::class);

        return $counting;
    }
}

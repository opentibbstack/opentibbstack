<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\GeneratesTotpCodes;
use OpenTibbStack\Core\Identity\VerifyTotp;

/**
 * Counts what one second-factor attempt really spends (Phase 2 task T12).
 *
 * The promise is that every outcome — no factor enrolled, a factor whose
 * enrolment was never confirmed, a value that is not six digits, a wrong code,
 * and a correct code that has already been used — costs the same number of code
 * computations, so that one refusal cannot be told from another by how long it
 * took. That is a property of a count, and this trait is how a test reads it.
 *
 * A decorator in front of the real generator, exactly as
 * {@see CountsHashOperations} puts one in front of the real hasher and for the
 * same reasons: every call behaves as it would in production, the count is of
 * real work, and nothing depends on whether something had resolved the service
 * first.
 *
 * No wall-clock assertion is made anywhere in the suite. A timing comparison is
 * flaky, and a flaky test of a security property gets muted.
 */
trait CountsTotpOperations
{
    /**
     * Put a counting generator in front of the real one, for everything the
     * second-factor path resolves.
     *
     * The singletons that were handed the real generator are forgotten, so the
     * next resolution takes the decorator. Call this before the request under
     * test.
     */
    protected function countTotpOperations(): GeneratesTotpCodes
    {
        $real = $this->app->make(Totp::class);

        $counting = new class($real) implements GeneratesTotpCodes
        {
            /**
             * How many codes were computed. Three per attempt, whatever the
             * answer.
             */
            public int $codes = 0;

            /**
             * How many secrets were generated: one per enrolment, and one per
             * attempt that had no usable secret to compare against.
             */
            public int $secrets = 0;

            public function __construct(private readonly GeneratesTotpCodes $inner) {}

            public function newSecret(): string
            {
                $this->secrets++;

                return $this->inner->newSecret();
            }

            public function step(int $timestamp): int
            {
                return $this->inner->step($timestamp);
            }

            public function codeFor(string $secret, int $step): string
            {
                $this->codes++;

                return $this->inner->codeFor($secret, $step);
            }

            public function provisioningUri(string $secret, string $label, string $issuer): string
            {
                return $this->inner->provisioningUri($secret, $label, $issuer);
            }
        };

        $this->app->instance(GeneratesTotpCodes::class, $counting);

        // The second-factor service and the contract binding were both handed
        // the real generator when they were built, and both are singletons.
        $this->app->forgetInstance(VerifyTotp::class);
        $this->app->forgetInstance(VerifiesSecondFactor::class);

        return $counting;
    }
}

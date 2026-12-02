<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

/**
 * Fixture: weak randomness. Every call below must be reported by the ban in
 * phpstan-disallowed.neon, and the identifier in the EXPECT comment is what the
 * fixture test asserts on. Never executed.
 */
final class WeakRandomness
{
    public function weakRandomness(): void
    {
        rand(1, 10); // EXPECT: ots.weakRandom.rand
        mt_rand(1, 10); // EXPECT: ots.weakRandom.mtRand
        uniqid(); // EXPECT: ots.weakRandom.uniqid
    }
}

<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

/**
 * Fixture: unserialize(), banned everywhere because any reachable call is an
 * object-injection surface. Never executed.
 */
final class Deserialisation
{
    public function deserialisation(string $payload): void
    {
        unserialize($payload); // EXPECT: ots.unserialize
    }
}

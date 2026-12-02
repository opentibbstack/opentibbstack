<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

/**
 * Fixture: weak hashing, including hash() narrowed to the md5 and sha1
 * algorithms. hash() with a strong algorithm must stay unreported, which the
 * fixture test checks as well. Never executed.
 */
final class WeakHashing
{
    public function weakHashing(string $value): void
    {
        md5($value); // EXPECT: ots.weakHash.md5
        sha1($value); // EXPECT: ots.weakHash.sha1
        hash('md5', $value); // EXPECT: ots.weakHash.hashMd5
        hash('MD5', $value); // EXPECT: ots.weakHash.hashMd5
        hash('sha1', $value); // EXPECT: ots.weakHash.hashSha1
        hash(algo: 'sha1', data: $value); // EXPECT: ots.weakHash.hashSha1
    }

    public function strongHashingStaysAllowed(string $value): string
    {
        return hash('sha256', $value);
    }
}

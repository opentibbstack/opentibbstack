<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

/**
 * Fixture: debug output helpers. Rule 11 forbids decrypted personal data
 * reaching output, so these are banned everywhere. Never executed.
 *
 * dd() is declared to return never, which would make anything after it
 * unreachable and unanalysed, so it sits in its own method.
 */
final class DebugOutput
{
    public function debugOutput(string $value): void
    {
        dump($value); // EXPECT: ots.debug.dump
        var_dump($value); // EXPECT: ots.debug.varDump
        print_r($value); // EXPECT: ots.debug.printR
    }

    public function debugAndDie(string $value): void
    {
        dd($value); // EXPECT: ots.debug.dd
    }
}

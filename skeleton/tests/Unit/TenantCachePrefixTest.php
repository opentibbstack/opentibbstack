<?php

declare(strict_types=1);

use OpenTibbStack\Core\Tenancy\TenantCachePrefix;

/*
 * The tenant cache prefix, as a pure function (Phase 1 task T8).
 *
 * No application and no Redis: this is the arithmetic that decides whether two
 * practices can see each other's cache entries, and it is worth proving on its
 * own. The live behaviour — that the framework actually sets this prefix, and
 * that the session goes with it — is `tests/Feature/TenantCachePrefixTest.php`
 * and the isolation matrix.
 */

it('ends every prefix with the terminator', function (): void {
    expect(TenantCachePrefix::forTenantId(1))->toEndWith(TenantCachePrefix::TERMINATOR)
        ->and(TenantCachePrefix::CENTRAL)->toEndWith(TenantCachePrefix::TERMINATOR);
});

it('keeps one tenant out of the key space of a tenant whose id it is a prefix of', function (): void {
    // The trap this class exists for. Tenant 1 and tenant 12, and the harness's
    // own N / N * 10 pair: without the trailing colon the first prefix would be
    // a prefix of the second, and anything that works on key prefixes would
    // read across.
    $pairs = [[1, 12], [7, 70], [1_234_567, 12_345_670]];

    foreach ($pairs as [$shorter, $longer]) {
        $short = TenantCachePrefix::forTenantId($shorter);
        $long = TenantCachePrefix::forTenantId($longer);

        expect($short)->not->toBe($long)
            ->and(str_starts_with($long, $short))->toBeFalse()
            ->and(str_starts_with($short, $long))->toBeFalse();
    }
});

it('gives two different tenants two different prefixes', function (): void {
    $prefixes = array_map(
        static fn (int $id): string => TenantCachePrefix::forTenantId($id),
        [1, 2, 10, 11, 100, 1_000_000],
    );

    expect($prefixes)->toBe(array_values(array_unique($prefixes)));
});

it('never produces the central prefix for a tenant', function (): void {
    foreach ([1, 9, 10, 99, 1_000] as $id) {
        expect(TenantCachePrefix::forTenantId($id))->not->toBe(TenantCachePrefix::CENTRAL);
    }

    expect(TenantCachePrefix::isTenantPrefix(TenantCachePrefix::CENTRAL))->toBeFalse();
});

it('never produces an empty prefix', function (): void {
    // An empty prefix would put central keys in the same key space a tenant
    // writes into.
    expect(TenantCachePrefix::forTenantId(1))->not->toBe('')
        ->and(TenantCachePrefix::CENTRAL)->not->toBe('');
});

it('refuses an id that is not a positive integer', function (int $id): void {
    expect(static fn (): string => TenantCachePrefix::forTenantId($id))
        ->toThrow(RuntimeException::class);
})->with([0, -1, -1_000_000]);

it('recognises its own prefixes and nothing else', function (): void {
    expect(TenantCachePrefix::isTenantPrefix(TenantCachePrefix::forTenantId(42)))->toBeTrue()
        ->and(TenantCachePrefix::isTenantPrefix('ots:t:42'))->toBeFalse()
        ->and(TenantCachePrefix::isTenantPrefix('ots:t:0:'))->toBeFalse()
        ->and(TenantCachePrefix::isTenantPrefix('ots:t:042:'))->toBeFalse()
        ->and(TenantCachePrefix::isTenantPrefix('ots:t:4x2:'))->toBeFalse()
        ->and(TenantCachePrefix::isTenantPrefix(''))->toBeFalse();
});

<?php

declare(strict_types=1);

use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantQueue;

/*
 * Queue name composition and validation (Phase 1 task T9).
 *
 * No database, no Redis, no application: this is the arithmetic of the name, and
 * the second check AGENTS.md rule 21 asks for on an identifier the framework
 * generates — "every part of them that is not a constant is pattern-validated
 * before it is quoted … re-checked against a word-character class", with "a test
 * that proves it refuses anything off-pattern".
 */

it('composes a tenant queue name from the tenant id', function (): void {
    expect(TenantQueue::forTenantId(7))->toBe('ots-t-7')
        ->and(TenantQueue::forTenantId(70))->toBe('ots-t-70');
});

it('composes a lane inside a tenant queue', function (): void {
    expect(TenantQueue::forTenantId(7, 'high'))->toBe('ots-t-7:high')
        ->and(TenantQueue::forTenantId(7, 'low-priority'))->toBe('ots-t-7:low-priority');
});

it('composes the central queue, which is never the empty string', function (): void {
    expect(TenantQueue::central())->toBe('ots-central')
        ->and(TenantQueue::central())->not->toBe('')
        ->and(TenantQueue::central('high'))->toBe('ots-central:high');
});

it('reads a tenant name from a model', function (): void {
    $tenant = new Tenant;
    $tenant->id = 12;

    expect(TenantQueue::forTenant($tenant))->toBe('ots-t-12')
        ->and(TenantQueue::forTenant($tenant, 'high'))->toBe('ots-t-12:high');
});

it('tells one tenant\'s queue from another whose id is a decimal prefix', function (): void {
    // The same trap the isolation harness uses for database names: 7 and 70.
    // A prefix comparison would say ots-t-70 belongs to tenant 7.
    expect(TenantQueue::tenantIdIn('ots-t-7'))->toBe(7)
        ->and(TenantQueue::tenantIdIn('ots-t-70'))->toBe(70)
        ->and(TenantQueue::tenantIdIn('ots-t-7:high'))->toBe(7)
        ->and(TenantQueue::tenantIdIn('ots-t-70:high'))->toBe(70);
});

it('reports no tenant for the central queue and for a foreign name', function (): void {
    expect(TenantQueue::tenantIdIn('ots-central'))->toBeNull()
        ->and(TenantQueue::tenantIdIn('ots-central:high'))->toBeNull()
        ->and(TenantQueue::tenantIdIn('default'))->toBeNull()
        ->and(TenantQueue::tenantIdIn(''))->toBeNull()
        ->and(TenantQueue::tenantIdIn('ots-t-'))->toBeNull();
});

it('recognises the central queue, with and without a lane', function (): void {
    expect(TenantQueue::isCentral('ots-central'))->toBeTrue()
        ->and(TenantQueue::isCentral('ots-central:high'))->toBeTrue()
        ->and(TenantQueue::isCentral('ots-t-7'))->toBeFalse()
        ->and(TenantQueue::isCentral('default'))->toBeFalse();
});

it('accepts only the names it composes', function (string $name, bool $valid): void {
    expect(TenantQueue::isValid($name))->toBe($valid);
})->with([
    'tenant' => ['ots-t-7', true],
    'tenant with lane' => ['ots-t-7:high', true],
    'central' => ['ots-central', true],
    'central with lane' => ['ots-central:high', true],

    // Everything below is refused, and each one is a way a name could go wrong.
    'a plain word' => ['default', false],
    'no id' => ['ots-t-', false],
    'a leading zero, so two names for one tenant' => ['ots-t-07', false],
    'id zero, which no tenant has' => ['ots-t-0', false],
    'a non-numeric id' => ['ots-t-seven', false],
    'two lanes' => ['ots-t-7:high:low', false],
    'an uppercase lane' => ['ots-t-7:HIGH', false],
    'a lane with a space' => ['ots-t-7:two words', false],
    'a lane with a quote' => ["ots-t-7:it's", false],
    'the wrong prefix' => ['ots-tenant-7', false],
    'something before the prefix' => ['x-ots-t-7', false],
    'something after the id' => ['ots-t-7x', false],
    'the empty string' => ['', false],
]);

it('refuses a name that differs from a valid one only by a trailing newline', function (string $name): void {
    // `$` matches immediately before a final newline as well as at the end of
    // the subject, so a pattern anchored with `$` and no `D` modifier accepts a
    // name with one appended (task T12b). NAME_PATTERN is anchored with `\z`
    // and `/D` instead.
    expect(TenantQueue::isValid($name))->toBeFalse();
})->with([
    'tenant' => "ots-t-7\n",
    'tenant with lane' => "ots-t-7:high\n",
    'central' => "ots-central\n",
]);

it('refuses an off-pattern lane rather than dropping it', function (string $lane): void {
    // Dropping the lane would move the work to a different queue than the caller
    // named and say nothing, which on a platform where a queue name is an
    // isolation boundary is the worst of the three options.
    expect(fn (): string => TenantQueue::forTenantId(7, $lane))
        ->toThrow(RuntimeException::class);
})->with([
    'uppercase' => 'HIGH',
    'a space' => 'two words',
    'a colon, which would add a segment' => 'high:low',
    'an underscore' => 'high_priority',
    'over 32 characters' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    // LANE_PATTERN, for the same reason as the name pattern above: a trailing
    // newline is not part of a lane (task T12b).
    'a trailing newline' => "high\n",
]);

it('refuses to compose a name from an id that cannot produce one', function (): void {
    // The second check: a generated name is proved to be on pattern before
    // anything uses it, so an id that is not a positive integer cannot become a
    // queue name even though the type system allows it through.
    expect(fn (): string => TenantQueue::forTenantId(0))->toThrow(RuntimeException::class)
        ->and(fn (): string => TenantQueue::forTenantId(-1))->toThrow(RuntimeException::class);
});

it('keeps the central name out of reach of the tenant pattern', function (): void {
    // ots-central cannot be produced by forTenantId(), because an id is digits
    // and never the word "central". The same property TenantCachePrefix relies
    // on for ots:central:.
    foreach ([1, 7, 70, 123456789] as $id) {
        expect(TenantQueue::forTenantId($id))->not->toBe(TenantQueue::CENTRAL)
            ->and(TenantQueue::isCentral(TenantQueue::forTenantId($id)))->toBeFalse();
    }
});

<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use Tests\Support\RollsBackLandlordRows;

/*
 * Memberships: who belongs to which practice (Phase 2 deliverable 1,
 * decisions 0004 and 0008, task T1).
 *
 * Mostly schema assertions, for the reason the audit-table test gives: a
 * constraint the database enforces holds for a hand-written row, a seeder and a
 * future procedural page, and a constraint only the model enforces does not.
 *
 * Nothing in task T1 reads a membership to permit or refuse anything — there is
 * no sign-in, no handoff token and no admission check — and nothing writes one.
 * What is proved here is that the row can only say true things: one membership
 * per pair, no membership for an identity or a tenant that does not exist, and
 * no deletion that quietly removes the record of who had access.
 *
 * Tenant rows are inserted directly rather than created through the tenancy
 * command: this file needs landlord rows to point foreign keys at, not tenant
 * databases or MySQL accounts. `db_password` holds an obvious non-credential,
 * which is also why nothing here goes through the model's cast.
 *
 * Task P2-T0c moved the four tests that only read the schema into
 * IdentitySchemaShapeTest, unchanged, and put what is left on a transaction per
 * test instead of a rebuilt schema per test. Nothing here runs DDL.
 */

uses(RollsBackLandlordRows::class);

/**
 * One landlord tenant row, with no database and no MySQL account behind it.
 */
function p2t1TenantRow(string $subdomain): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->insertGetId([
        'name' => 'Example Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_t_fake_'.$subdomain,
        'db_username' => 'ots_t_fake_'.$subdomain,
        'db_password' => 'not-a-real-credential',
        'state' => TenantState::Active->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * One identity row, with no model and no normalisation.
 *
 * `account_type` is named because task T2 made the column NOT NULL with no
 * default: an insert that omits it is refused by the database.
 */
function p2t1MemberIdentityRow(string $email): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insertGetId([
        'email' => $email,
        'password' => null,
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function p2t1MembershipRow(int $identityId, int $tenantId): void
{
    DB::connection(LandlordMigrations::CONNECTION)->table(IdentityTenant::TABLE)->insert([
        'identity_id' => $identityId,
        'tenant_id' => $tenantId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('lets one identity belong to several tenants', function (): void {
    // Decision 0004: one login, access set per tenant. This is the shape the
    // tenant picker of deliverable 4 reads.
    $identity = p2t1MemberIdentityRow('max@example.invalid');

    p2t1MembershipRow($identity, p2t1TenantRow('alpha'));
    p2t1MembershipRow($identity, p2t1TenantRow('beta'));

    $count = DB::connection(LandlordMigrations::CONNECTION)
        ->table(IdentityTenant::TABLE)
        ->where('identity_id', $identity)
        ->count();

    expect($count)->toBe(2);
});

it('lets one tenant hold several identities', function (): void {
    $tenant = p2t1TenantRow('alpha');

    p2t1MembershipRow(p2t1MemberIdentityRow('max@example.invalid'), $tenant);
    p2t1MembershipRow(p2t1MemberIdentityRow('sam@example.invalid'), $tenant);

    $count = DB::connection(LandlordMigrations::CONNECTION)
        ->table(IdentityTenant::TABLE)
        ->where('tenant_id', $tenant)
        ->count();

    expect($count)->toBe(2);
});

it('refuses a duplicate membership for one identity and one tenant', function (): void {
    // The database refuses it concurrently and without the application having to
    // be right, which is the same reason the tenants table has three unique
    // columns rather than a creation command that promises to be careful.
    $identity = p2t1MemberIdentityRow('max@example.invalid');
    $tenant = p2t1TenantRow('alpha');

    p2t1MembershipRow($identity, $tenant);

    expect(static fn () => p2t1MembershipRow($identity, $tenant))
        ->toThrow(QueryException::class);
});

it('refuses a membership naming an identity that does not exist', function (): void {
    $tenant = p2t1TenantRow('alpha');

    expect(static fn () => p2t1MembershipRow(9_999_999, $tenant))
        ->toThrow(QueryException::class);
});

it('refuses a membership naming a tenant that does not exist', function (): void {
    $identity = p2t1MemberIdentityRow('max@example.invalid');

    expect(static fn () => p2t1MembershipRow($identity, 9_999_999))
        ->toThrow(QueryException::class);
});

it('refuses deleting a tenant that still has a membership', function (): void {
    // Decision 0008 read precisely: no code path deletes a tenant database
    // automatically, and deletion is a manual, two-person, logged step after
    // export and a grace period — so a tenant row can eventually be deleted, by
    // a human, through the Phase 8 procedure. Restrict means that procedure
    // stops at the memberships, which is the right place for it to stop: what
    // happens to the record of who had access to a practice's records is for
    // Phase 8 to answer in writing, not for a cascade to answer silently.
    $tenant = p2t1TenantRow('alpha');

    p2t1MembershipRow(p2t1MemberIdentityRow('max@example.invalid'), $tenant);

    expect(static fn () => DB::connection(LandlordMigrations::CONNECTION)
        ->table('tenants')
        ->where('id', $tenant)
        ->delete())
        ->toThrow(QueryException::class);
});

it('refuses deleting an identity that still has a membership', function (): void {
    // The same fail-closed choice on the other side. Task T1 ships no delete
    // path for either, so the rule governs a path that does not exist yet: a
    // later task has to deal with the memberships explicitly and audit what it
    // did (AGENTS.md rule 18).
    $identity = p2t1MemberIdentityRow('max@example.invalid');

    p2t1MembershipRow($identity, p2t1TenantRow('alpha'));

    expect(static fn () => DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity)
        ->delete())
        ->toThrow(QueryException::class);
});

it('reads a membership from both sides through the models', function (): void {
    // The relation names are published surface (decision 0014 section 1), so
    // they are pinned by a test rather than by convention.
    $identityId = p2t1MemberIdentityRow('max@example.invalid');
    $tenantId = p2t1TenantRow('alpha');

    p2t1MembershipRow($identityId, $tenantId);

    $identity = Identity::query()->findOrFail($identityId);

    expect($identity->memberships)->toHaveCount(1)
        ->and($identity->memberships->first()?->tenant_id)->toBe($tenantId)
        ->and($identity->tenants)->toHaveCount(1)
        ->and($identity->tenants->first()?->subdomain)->toBe('alpha');

    $membership = IdentityTenant::query()->firstOrFail();

    expect($membership->identity?->id)->toBe($identityId)
        ->and($membership->tenant?->subdomain)->toBe('alpha');
});

it('returns no membership for a tenant the identity does not belong to', function (): void {
    // AGENTS.md rule 17: which tenants an identity may enter is resolved on the
    // server from these rows, never taken from input. A membership that does not
    // exist is the only answer a later admission check may get.
    $identityId = p2t1MemberIdentityRow('max@example.invalid');

    p2t1MembershipRow($identityId, p2t1TenantRow('alpha'));

    $other = p2t1TenantRow('beta');

    $identity = Identity::query()->findOrFail($identityId);

    expect($identity->memberships()->where('tenant_id', $other)->exists())->toBeFalse()
        ->and($identity->tenants()->whereKey($other)->exists())->toBeFalse();
});

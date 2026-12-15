<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\AddIdentityMembershipCommand;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\AddIdentityMembership;
use OpenTibbStack\Core\Identity\MembershipRefusal;
use OpenTibbStack\Core\Identity\MembershipRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\RollsBackLandlordRows;

/*
 * ots:add-identity-membership, the first thing that ever writes the
 * identity_tenant table (Phase 2 deliverable 1, decisions 0004, 0008 and 0017,
 * task T2b).
 *
 * This file covers the conversation, the tenant states and the two races the
 * locked read exists for. The duplicate pair, the real foreign-key failure, the
 * audit columns and the proof that no address reaches a log line are in
 * AddIdentityMembershipRefusalTest.
 *
 * Addresses are under reserved example domains, which can never route anywhere.
 * A tenant state and a tenant subdomain are tier C (decision 0005) and are safe
 * in a committed fixture; the practice name is never matched and never printed
 * (decision 0015).
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * {@see RollsBackLandlordRows} needs. Audit assertions read
 * $this->landlordAuditBaseline and never an absolute count.
 */

uses(RollsBackLandlordRows::class);

/**
 * One landlord tenant row, with no database and no MySQL account behind it.
 */
function p2t2bTenantRow(string $subdomain, TenantState $state = TenantState::Active): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->insertGetId([
        'name' => 'Example Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_t_fake_'.$subdomain,
        'db_username' => 'ots_t_fake_'.$subdomain,
        'db_password' => 'not-a-real-credential',
        'state' => $state->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * One identity row, with no model and no normalisation.
 */
function p2t2bIdentityRow(string $email): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insertGetId([
        'email' => $email,
        'password' => null,
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * How many memberships join this pair.
 */
function p2t2bMemberships(int $identityId, int $tenantId): int
{
    return DB::connection(LandlordMigrations::CONNECTION)
        ->table(IdentityTenant::TABLE)
        ->where('identity_id', $identityId)
        ->where('tenant_id', $tenantId)
        ->count();
}

/**
 * The audit entries this test wrote, in order.
 *
 * @return list<AuditEntry>
 */
function p2t2bEntries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

it('is registered', function (): void {
    expect(array_keys(Artisan::all()))->toContain('ots:add-identity-membership');
});

it('adds a membership, naming the identity by id and the tenant by subdomain', function (): void {
    $identity = p2t2bIdentityRow('max@example.invalid');
    $tenant = p2t2bTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha', 'identity' => (string) $identity])
        ->expectsOutputToContain('added: identity ['.$identity.']')
        ->expectsOutputToContain('at [alpha]')
        // A membership says access exists, not what it permits.
        ->expectsOutputToContain('decision 0018')
        ->assertExitCode(AddIdentityMembershipCommand::SUCCESS);

    expect(p2t2bMemberships($identity, $tenant))->toBe(1);
});

it('names the tenant by id as well', function (): void {
    // TenantSelection matches id or subdomain and nothing else, whatever the
    // tenant's state (decision 0015).
    $identity = p2t2bIdentityRow('max@example.invalid');
    $tenant = p2t2bTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', ['tenant' => (string) $tenant, 'identity' => (string) $identity])
        ->assertExitCode(AddIdentityMembershipCommand::SUCCESS);

    expect(p2t2bMemberships($identity, $tenant))->toBe(1);
});

it('permits active and read-only and refuses suspended and exited', function (TenantState $state): void {
    // The allowlist is in the writer, not in TenantWorkStates: that class answers
    // "may background work run" and "may a statement write", and a third caller
    // would make a later change to either silently change who may be given
    // access to a practice.
    $identity = p2t2bIdentityRow('max@example.invalid');
    $tenant = p2t2bTenantRow('alpha', $state);
    $baseline = $this->landlordAuditBaseline;

    // The command is never held in a variable: Laravel's PendingCommand runs it
    // when the chain is destroyed, so a variable would keep it unrun until after
    // the assertions below.
    if (AddIdentityMembership::permits($state)) {
        $this->artisan('ots:add-identity-membership', [
            'tenant' => 'alpha',
            'identity' => (string) $identity,
        ])->assertExitCode(AddIdentityMembershipCommand::SUCCESS);

        expect(p2t2bMemberships($identity, $tenant))->toBe(1);

        return;
    }

    $this->artisan('ots:add-identity-membership', [
        'tenant' => 'alpha',
        'identity' => (string) $identity,
    ])
        ->expectsOutputToContain('is in state ['.$state->value.']')
        ->expectsOutputToContain('decision 0008')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    expect(p2t2bMemberships($identity, $tenant))->toBe(0);

    // Exactly one refused entry, carrying the slug and the tenant it was about.
    $entries = p2t2bEntries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(AddIdentityMembership::AUDIT_ACTION_REFUSED)
        ->and($entries[0]->tenant_id)->toBe($tenant)
        ->and($entries[0]->subject_id)->toBeNull()
        ->and($entries[0]->context)->toBe([
            'identity_id' => $identity,
            'refusal' => MembershipRefusal::TenantState->value,
        ]);
})->with(TenantState::cases());

it('decides from the row it locks, not from a tenant loaded before the lock', function (): void {
    // The command resolves a tenant, may then prompt for an address, and only
    // then opens the transaction, so another operator can have suspended that
    // practice in between. The writer reads the row again under lockForUpdate()
    // inside the transaction and decides from that read.
    $identity = p2t2bIdentityRow('max@example.invalid');
    $tenantId = p2t2bTenantRow('alpha');

    $stale = Tenant::query()->findOrFail($tenantId);

    expect($stale->state)->toBe(TenantState::Active);

    DB::connection(LandlordMigrations::CONNECTION)
        ->table('tenants')
        ->where('id', $tenantId)
        ->update(['state' => TenantState::Suspended->value]);

    $caught = null;

    try {
        app(AddIdentityMembership::class)->add($identity, $stale);
    } catch (MembershipRefused $refusal) {
        $caught = $refusal;
    }

    expect($caught)->toBeInstanceOf(MembershipRefused::class)
        ->and($caught->refusal)->toBe(MembershipRefusal::TenantState)
        ->and($caught->getMessage())->toContain('is in state [suspended]')
        ->and(p2t2bMemberships($identity, $tenantId))->toBe(0);
});

it('refuses when the tenant row is gone by the time the lock is taken', function (): void {
    $identity = p2t2bIdentityRow('max@example.invalid');
    $tenantId = p2t2bTenantRow('alpha');

    $stale = Tenant::query()->findOrFail($tenantId);

    // Deletable only because it has no memberships: both foreign keys on
    // identity_tenant restrict on delete.
    DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->where('id', $tenantId)->delete();

    $baseline = $this->landlordAuditBaseline;
    $caught = null;

    try {
        app(AddIdentityMembership::class)->add($identity, $stale);
    } catch (MembershipRefused $refusal) {
        $caught = $refusal;
    }

    expect($caught)->toBeInstanceOf(MembershipRefused::class)
        ->and($caught->refusal)->toBe(MembershipRefusal::TenantAbsent)
        ->and($caught->getMessage())->toContain('is no longer there')
        ->and(p2t2bMemberships($identity, $tenantId))->toBe(0);

    $entries = p2t2bEntries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->context)->toBe([
            'identity_id' => $identity,
            'refusal' => MembershipRefusal::TenantAbsent->value,
        ]);
});

it('finds the identity from a prompted address and prints only its id', function (): void {
    $address = 'p2t2b-probe@example.invalid';
    $identity = p2t2bIdentityRow($address);
    $tenant = p2t2bTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha'])
        ->expectsQuestion('Email address', $address)
        ->expectsOutputToContain('added: identity ['.$identity.']')
        // The address is never echoed back: a terminal is scrollback and CI
        // output, which is the kind of place AGENTS.md rule 11 names.
        ->doesntExpectOutputToContain($address)
        ->doesntExpectOutputToContain('p2t2b-probe')
        ->doesntExpectOutputToContain('example.invalid')
        ->assertExitCode(AddIdentityMembershipCommand::SUCCESS);

    expect(p2t2bMemberships($identity, $tenant))->toBe(1);
});

it('folds a prompted address the way the write folded it', function (): void {
    // One normalisation for the write and for every lookup (decision 0017). The
    // address is typed with surrounding ASCII whitespace and in mixed case, which
    // is what a paste into a terminal looks like.
    $identity = p2t2bIdentityRow('max@example.invalid');
    $tenant = p2t2bTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha'])
        ->expectsQuestion('Email address', "  Max@Example.Invalid \n")
        ->assertExitCode(AddIdentityMembershipCommand::SUCCESS);

    expect(p2t2bMemberships($identity, $tenant))->toBe(1);
});

it('refuses an address that fails the edge checks, quoting nothing back', function (): void {
    // The same checks in the same order ots:create-identity runs, from the same
    // pure function, with this command's own last clause.
    $tenant = p2t2bTenantRow('alpha');
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha'])
        ->expectsQuestion('Email address', 'not-an-address')
        ->expectsOutputToContain('does not look like an email address')
        ->expectsOutputToContain('nothing was added')
        ->doesntExpectOutputToContain('not-an-address')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table(IdentityTenant::TABLE)
        ->where('tenant_id', $tenant)->count())->toBe(0)
        // Nothing was attempted, so nothing is audited either.
        ->and(p2t2bEntries($baseline))->toBe([]);
});

it('refuses a blank address without asking the database anything', function (): void {
    p2t2bTenantRow('alpha');
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha'])
        ->expectsQuestion('Email address', '   ')
        ->expectsOutputToContain('An email address is required and none was given, so nothing was added')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    expect(p2t2bEntries($baseline))->toBe([]);
});

it('refuses to prompt without an interactive terminal', function (): void {
    p2t2bTenantRow('alpha');
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:add-identity-membership', [
        'tenant' => 'alpha',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('needs an interactive terminal when no identity id is given')
        ->expectsOutputToContain('decision 0017')
        ->expectsOutputToContain('App code cannot')
        ->expectsOutputToContain('decision 0014')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    // Nothing was attempted, so nothing is audited either — the reading
    // ChangeTenantState gives a refusal that attempted nothing.
    expect(p2t2bEntries($baseline))->toBe([]);
});

it('needs no terminal when the identity id is given', function (): void {
    // The narrower consequence this command has, and ots:create-identity does
    // not: only the prompt path needs a terminal, so automation and a runbook
    // pass the id.
    $identity = p2t2bIdentityRow('max@example.invalid');
    $tenant = p2t2bTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', [
        'tenant' => 'alpha',
        'identity' => (string) $identity,
        '--no-interaction' => true,
    ])->assertExitCode(AddIdentityMembershipCommand::SUCCESS);

    expect(p2t2bMemberships($identity, $tenant))->toBe(1);
});

it('refuses an identity argument that is not an id, without echoing it', function (): void {
    // The commonest way to get this argument wrong is to pass an email address,
    // so a refusal that quoted it would print an address into a terminal and a
    // CI log (AGENTS.md rule 11, decision 0017). The guidance has to arrive
    // without the value.
    p2t2bTenantRow('alpha');
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:add-identity-membership', [
        'tenant' => 'alpha',
        'identity' => 'p2t2b-typo@example.invalid',
    ])
        ->expectsOutputToContain('The identity argument is an id')
        ->expectsOutputToContain('looks like an email address')
        ->expectsOutputToContain('decision 0017')
        ->expectsOutputToContain('Nothing was added')
        ->doesntExpectOutputToContain('p2t2b-typo@example.invalid')
        ->doesntExpectOutputToContain('p2t2b-typo')
        ->doesntExpectOutputToContain('example.invalid')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    expect(p2t2bEntries($baseline))->toBe([]);
});

it('refuses an identity argument that is not an id and not an address either', function (): void {
    // No `@`, so the address clause is not printed: the sentence says what the
    // argument is and what to do, and still quotes nothing.
    p2t2bTenantRow('alpha');

    $this->artisan('ots:add-identity-membership', ['tenant' => 'alpha', 'identity' => 'p2t2bnotanid'])
        ->expectsOutputToContain('The identity argument is an id')
        ->expectsOutputToContain('Omit the argument to be asked for the email address instead')
        ->doesntExpectOutputToContain('p2t2bnotanid')
        ->doesntExpectOutputToContain('looks like an email address')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);
});

it('refuses a tenant it cannot name, before it asks for anything', function (): void {
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:add-identity-membership', ['tenant' => 'nosuchpractice'])
        ->expectsOutputToContain('No tenant matches [nosuchpractice]')
        ->expectsOutputToContain('decision 0015')
        ->expectsOutputToContain('Nothing was added')
        ->assertExitCode(AddIdentityMembershipCommand::FAILURE);

    expect(p2t2bEntries($baseline))->toBe([]);
});

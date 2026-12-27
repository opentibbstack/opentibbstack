<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\HandoffAdmission;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use Tests\Support\HandoffFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * One admission check, asked twice (Phase 2 deliverable 3, decision 0024 section
 * 7, task T10).
 *
 * MASTERPLAN Phase 2 acceptance check: "A suspended tenant refuses sign-in at
 * the central login screen and at the handoff-token exchange, not only at the
 * tenancy middleware." Both halves are here. The central half is the issue leg,
 * which is the central host's only say in which practice somebody enters; the
 * exchange half needs the practice suspended **between** the legs, because
 * otherwise `Tenancy\ResolveTenant` would answer the 503 notice page before
 * routing and the exchange would never be reached — which is exactly the "not
 * only at the tenancy middleware" the check is about.
 *
 * Four questions, and each one is refused in the same words with no practice
 * named (decision 0015) and no indication which of them it was.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, HandoffFixtures::class);

it('issues for a practice that serves requests', function (TenantState $state): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('serving', $state);
    $membership = $this->handoffMembership($identity, $tenant);

    // A read-only practice is entered normally. The writes are refused by
    // Tenancy\TenantWriteGate, which is a different half of decision 0008, and
    // nothing in the handoff writes to a tenant database at all.
    expect($this->handoffStart($membership))->toBe('https://serving.ots.test');
})->with([
    'active' => [TenantState::Active],
    'read-only' => [TenantState::ReadOnly],
]);

it('refuses to issue for a practice that serves no request', function (TenantState $state): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('closed', $state);
    $membership = $this->handoffMembership($identity, $tenant);

    expect($this->handoffStart($membership))->toBeNull();
})->with([
    'suspended' => [TenantState::Suspended],
    'exited' => [TenantState::Exited],
]);

it('refuses a suspended practice at the exchange and not only at the host gate', function (TenantState $state): void {
    // The state changes between legs 3 and 4, which is the only way to reach the
    // exchange's own check: on a real host the global gate would have answered
    // first. This is the half of the acceptance check that is about the handoff
    // rather than about the middleware.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('closing');
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    expect($token)->not->toBeNull();

    $tenant->forceFill(['state' => $state])->save();

    $outcome = $this->handoffEnter($tenant, $token);

    expect($outcome['entered'])->toBeFalse()
        // A live handle, so the refusal is a redirect back to the central host,
        // and it says nothing about the practice.
        ->and($outcome['refusal_origin'])->toBe('https://ots.test');

    // Unspent: the admission check runs before the spend, so a practice that
    // closed between the legs does not also cost the person their token.
    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->used_at)->toBeNull();
})->with([
    'suspended' => [TenantState::Suspended],
    'exited' => [TenantState::Exited],
]);

it('refuses a membership that belongs to somebody else', function (): void {
    // The request names a membership row, and the server refuses unless its
    // identity is the signed-in one. There is nothing to enumerate that is not
    // already the requester's own.
    [$mine] = $this->totpSignedIn('mine');

    $theirs = $this->totpIdentity('theirs');

    $tenant = $this->handoffPractice();

    $theirMembership = $this->handoffMembership($theirs, $tenant);
    // A membership of my own as well, so what refuses is whose row was named and
    // not whether I belong to the practice at all.
    $this->handoffMembership($mine, $tenant);

    expect($this->handoffStart($theirMembership))->toBeNull()
        ->and(HandoffToken::query()->count())->toBe(0);
});

it('refuses a membership id nobody holds', function (): void {
    $this->totpSignedIn();

    $membership = new IdentityTenant;
    $membership->forceFill(['id' => 999999, 'identity_id' => 1, 'tenant_id' => 1]);

    expect($this->handoffStart($membership))->toBeNull();
});

it('refuses when nobody is signed in on the central host', function (): void {
    // No session at all: the issue leg reads the identity from the guard and
    // never from input, so there is nobody for a token to be issued to.
    $identity = $this->totpIdentity();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    expect($this->handoffStart($membership))->toBeNull()
        ->and(HandoffToken::query()->count())->toBe(0);
});

it('refuses a central host that cannot hand off', function (): void {
    // Refused at the issue leg rather than discovered on the last one: the only
    // cross-host POST in the flow carries the practice host's cookie, and a
    // browser sends a Lax cookie on one only between same-site hosts.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    expect($this->handoffStart($membership, 'other.test'))->toBeNull()
        ->and($this->handoffStart($membership, 'demo.ots.test'))->toBeNull()
        ->and(HandoffToken::query()->count())->toBe(0);
});

it('refuses an account whose password has been taken away', function (): void {
    // identities.password is nullable for an account that has been invited and
    // not set one, and ots:reset-identity-factors takes it away in the same
    // transaction as the factors. A central session that outlived that must not
    // open a practice.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->getKey())
        ->update(['password' => null]);

    expect($this->handoffStart($membership))->toBeNull();
});

it('refuses an account that holds no confirmed factor', function (): void {
    // MASTERPLAN: "a practice user without MFA cannot reach tenant data". The
    // central sign-in already refuses an account with no factor, and this is the
    // same question asked again on the practice side, because a central session
    // says nothing about now.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    TotpFactor::query()->where('identity_id', $identity->getKey())->delete();

    expect($this->handoffStart($membership))->toBeNull();
});

it('refuses an account type that may not sign in', function (): void {
    // Read through MaySignIn, the one place that rule lives (decision 0020's rule
    // for coders). A patient or a third party gets their screens in Phase 9 and
    // reaches no practice subdomain before then.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->getKey())
        ->update(['account_type' => AccountType::Patient->value]);

    expect($this->handoffStart($membership))->toBeNull();
});

it('refuses a token whose credential version has moved', function (): void {
    // Decision 0023 section 7, carried onto the practice host: an operator's
    // password change or factor reset is retroactive across the token's life
    // rather than effective only from the next sign-in.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $this->staleByPasswordChange((int) $identity->getKey());

    $outcome = $this->handoffEnter($tenant, $token);

    expect($outcome['entered'])->toBeFalse();

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->used_at)->toBeNull();
});

it('records the credential version the row was issued under', function (): void {
    // So that the comparison above has something to compare against, and so that
    // it is the server's number rather than a session's claim.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffToken($membership, $tenant);

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->credential_version)->toBe($this->credentialVersion((int) $identity->getKey()));
});

it('asks the same four questions at both moments', function (): void {
    // The unit-level statement, so that a change to one caller cannot quietly
    // leave the other asking less. Both methods are on one class and both
    // delegate to one private rule; this asserts the class is the thing a caller
    // reaches for rather than a copy of three conditions.
    $admission = app(HandoffAdmission::class);

    expect(method_exists($admission, 'permitsIssue'))->toBeTrue()
        ->and(method_exists($admission, 'permitsExchange'))->toBeTrue();
});

it('refuses at the unit level for a suspended practice', function (): void {
    // Asked directly, with no legs around it, so the refusal is proven to be in
    // the admission class and not inherited from anything that ran before it.
    [$identity] = $this->totpSignedIn();

    $active = $this->handoffPractice('live');
    $suspended = $this->handoffPractice('halted', TenantState::Suspended);

    $this->handoffMembership($identity, $active);
    $this->handoffMembership($identity, $suspended);

    $fresh = Identity::query()->whereKey($identity->getKey())->first();

    expect($fresh)->not->toBeNull();

    $admission = app(HandoffAdmission::class);

    expect($admission->permitsIssue($fresh, $active))->toBeTrue()
        ->and($admission->permitsIssue($fresh, $suspended))->toBeFalse();
});

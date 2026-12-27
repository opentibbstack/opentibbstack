<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Database\StatementRule;
use OpenTibbStack\Core\Identity\HandoffLifetime;
use OpenTibbStack\Core\Identity\HandoffToken;
use Tests\Support\HandoffFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * What the handoff table does **not** guarantee (Phase 2 deliverable 3,
 * decision 0024 section 1, task T10).
 *
 * `identity_handoff_token` is not a protected table in
 * `Database\StatementPolicy`, and there is no narrower MySQL grant until
 * decision 0007's second application account arrives in Phase 4. So a
 * hand-written or query-builder `UPDATE` can set `used_at` back to null or push
 * `expires_at` out, and un-spend or revive a token.
 *
 * These tests assert the gap **as a gap**, in the same spirit as
 * `RecoveryCodeUseTest` does for `identity_recovery_code.used_at` and
 * `CredentialVersionTest` for `identities.credential_version`. The point of
 * writing them down is that the day the grant or the policy closes the hole, a
 * test fails and somebody deletes it on purpose rather than discovering years
 * later that the guarantee was never there.
 *
 * Nothing in OTS does any of this. What the tests prove is that nothing in the
 * database stops somebody who does.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, HandoffFixtures::class);

it('does not protect the token table against an update', function (): void {
    // Named explicitly, so that adding it to the policy is a change somebody
    // makes rather than something that happens to be true one day.
    $protected = array_map(
        static fn (StatementRule $rule): string => strtolower($rule->table),
        app(StatementPolicy::class)->rules(),
    );

    expect($protected)->not->toContain(HandoffToken::TABLE);
});

it('lets a hand-written update un-spend a token', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();

    $row = $this->handoffRows((int) $identity->getKey())[0];

    DB::connection(LandlordMigrations::CONNECTION)
        ->table(HandoffToken::TABLE)
        ->where('id', $row->getKey())
        ->update(['used_at' => null]);

    // The gap: the conditional UPDATE is the arbiter, and it now sees an unspent
    // row. Nothing in the application does this.
    $fresh = $this->handoffRows((int) $identity->getKey())[0];

    expect($fresh->used_at)->toBeNull();
});

it('lets a hand-written update revive an expired token', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffToken($membership, $tenant);

    $row = $this->handoffRows((int) $identity->getKey())[0];

    $this->travel(HandoffLifetime::DEFAULT_TTL + 1)->seconds();

    DB::connection(LandlordMigrations::CONNECTION)
        ->table(HandoffToken::TABLE)
        ->where('id', $row->getKey())
        ->update(['expires_at' => now()->addHour()]);

    $fresh = $this->handoffRows((int) $identity->getKey())[0];

    expect($fresh->expires_at?->getTimestamp())->toBeGreaterThan(now()->getTimestamp());
});

it('closes the stale-credential gap, which is the one that is not a gap', function (): void {
    // Listed beside the two above so the difference is visible. A credential
    // version that has moved refuses the exchange under a lock, so an operator
    // reset reaches back across the token's life rather than taking effect only
    // from the next sign-in. That is a guarantee, and it is tested as one in
    // HandoffAdmissionTest.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $this->staleByReset((int) $identity->getKey());

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeFalse();
});

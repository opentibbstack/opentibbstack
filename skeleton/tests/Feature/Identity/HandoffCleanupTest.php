<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Identity\HandoffLifetime;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Identity\HandoffTokens;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Dead token rows are removed on the write path (Phase 2 deliverable 3,
 * decision 0024 section 2, task T10).
 *
 * There is no scheduler for landlord rows in Phase 2 and a token table is not a
 * log, so every issue deletes **that identity's** spent and expired rows, inside
 * the transaction that is already open and under the lock that is already held.
 *
 * The thing worth proving is what the deletion does not take with it: both facts
 * the platform keeps — that a token was issued, and that it was exchanged — are
 * audit entries, append-only and never pruned, and they outlive the row by
 * design.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

it('removes a spent row the next time a token is issued', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $first = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $first)['entered'])->toBeTrue()
        ->and($this->handoffRows((int) $identity->getKey()))->toHaveCount(1);

    $this->handoffToken($membership, $tenant);

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->used_at)->toBeNull();
});

it('removes an expired row the next time a token is issued', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffToken($membership, $tenant);

    $this->travel(HandoffLifetime::DEFAULT_TTL + 1)->seconds();

    $this->handoffToken($membership, $tenant);

    expect($this->handoffRows((int) $identity->getKey()))->toHaveCount(1);
});

it('leaves a live row alone', function (): void {
    // Only spent and expired rows go. Somebody who opens two practices in two
    // tabs within the window holds two live tokens, and neither sweeps the
    // other.
    [$identity] = $this->totpSignedIn();

    $first = $this->handoffPractice('alpha');
    // Not `beta`, which is a reserved subdomain no practice can hold.
    $second = $this->handoffPractice('bravo');

    $firstMembership = $this->handoffMembership($identity, $first);
    $secondMembership = $this->handoffMembership($identity, $second);

    $this->handoffToken($firstMembership, $first);
    $this->handoffToken($secondMembership, $second);

    expect($this->handoffRows((int) $identity->getKey()))->toHaveCount(2);
});

it('leaves another identity rows alone', function (): void {
    // Bounded to the identity being served: a busy platform's cleanup must not
    // be a table scan, and one person's issue must not touch another person's
    // credentials.
    [$other] = $this->totpSignedIn('other');

    $tenant = $this->handoffPractice();
    $otherMembership = $this->handoffMembership($other, $tenant);

    $otherToken = $this->handoffToken($otherMembership, $tenant);

    expect($this->handoffEnter($tenant, $otherToken)['entered'])->toBeTrue();

    // A spent row for `other` is now on the table. Somebody else issues.
    [$mine] = $this->totpSignedIn('mine');

    $myMembership = $this->handoffMembership($mine, $tenant);

    $this->handoffToken($myMembership, $tenant);

    expect($this->handoffRows((int) $other->getKey()))->toHaveCount(1)
        ->and($this->handoffRows((int) $mine->getKey()))->toHaveCount(1);
});

it('loses no audited fact when a row is swept', function (): void {
    // The row is a credential, not a record. An operator reconstructing "who
    // entered this practice" reads the audit log and never this table.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $floor = (int) AuditEntry::query()->max('id');

    $first = $this->handoffToken($membership, $tenant);

    $this->handoffEnter($tenant, $first);

    // The issue that sweeps the row above.
    $this->handoffToken($membership, $tenant);

    $actions = AuditEntry::query()
        ->where('id', '>', $floor)
        ->orderBy('id')
        ->pluck('action')
        ->all();

    expect($actions)->toBe([
        HandoffTokens::AUDIT_ACTION_ISSUED,
        SignInSession::AUDIT_ACTION_HANDOFF,
        HandoffTokens::AUDIT_ACTION_ISSUED,
    ]);
});

it('cannot have its parent rows deleted out from under it', function (): void {
    // Both foreign keys restrict. A cascade must not quietly remove a
    // credential, and task T10 ships the only delete path there is.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffToken($membership, $tenant);

    expect(HandoffToken::query()->count())->toBe(1);

    expect(static fn () => $identity->delete())->toThrow(QueryException::class);
});

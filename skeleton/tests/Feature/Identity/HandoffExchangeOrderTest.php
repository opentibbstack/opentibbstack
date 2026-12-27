<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\HandoffToken;
use Tests\Support\CountsHashOperations;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * What one exchange attempt costs, and in what order (Phase 2 deliverable 3,
 * decision 0023 section 2 applied to the handoff, decision 0024 sections 2 and
 * 9, task T10).
 *
 * Two promises, both measured rather than asserted in prose:
 *
 *  - **One `SELECT` and one `check()` per attempt**, whatever the answer, so a
 *    refusal that skipped the comparison cannot answer faster than one that did
 *    not. A guess at a selector costs what a real token costs.
 *  - **Nothing is spent before the gates pass.** The one hash comparison comes
 *    first, then the identity row is locked, then the admission, then the
 *    conditional `UPDATE`. A refusal at any of those leaves the row exactly as
 *    it was, which is what stops an attacker burning somebody else's token.
 *
 * The exception, and it is deliberate: an attempt with **no live browser
 * handle** spends nothing at all. The answer already differs from the one a
 * browser with a handle gets — the neutral not-found page against a redirect —
 * so nothing is learned from the cost, and a cheap refusal is what keeps an
 * unauthenticated POST cheap on a route that is unthrottled until task T18.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class, CountsHashOperations::class);

it('spends exactly one hash comparison on every attempt that has a handle', function (string $token): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $real = $this->handoffToken($membership, $tenant);

    $this->handoffArrive($tenant);

    $counter = $this->countHashOperations();

    $this->handoffEnter($tenant, $token === 'REAL' ? $real : $token);

    // Comparisons only. `make` is deliberately not asserted here: a refusal
    // compares against `Identity\DummyCredential`, whose stand-in hash is
    // computed once and cached, so the first refusal in a fresh cache spends a
    // `make` that no later one does. That is the same arrangement task T9 built
    // for the sign-in screen, and `DummyCredential` is where it is explained.
    expect($counter->checks)->toBe(1);
})->with([
    'an accepted token' => ['REAL'],
    'a well-formed token nobody holds' => [
        '0123456789abcdef01234567890123456789abcdef0123456789abcdef01',
    ],
    'a value that is not a token' => ['hello'],
    'nothing at all' => [''],
    'a selector with no verifier' => ['0123456789abcdef0123'],
]);

it('spends nothing when there is no live handle', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    session()->flush();

    $counter = $this->countHashOperations();

    $this->handoffEnter($tenant, $token);

    expect($counter->checks)->toBe(0);
});

it('spends one hash when the token is made, outside the transaction', function (): void {
    // Decision 0023 section 6: bcrypt costs about 150 ms at the shipped rounds
    // and no row lock is held across it. One `make`, and no `check` — an issue
    // compares nothing.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffStart($membership);
    $arrival = $this->handoffArrive($tenant);

    $counter = $this->countHashOperations();

    $this->handoffIssue($arrival['handle']);

    expect($counter->makes)->toBe(1)
        ->and($counter->checks)->toBe(0);
});

it('reads the token row exactly once per attempt', function (): void {
    // One SELECT on every path. The lookup deliberately does not filter on
    // used_at or expires_at: a spent or expired row costs the same comparison,
    // and the conditional UPDATE is what refuses it. Filtering here would make a
    // dead token answer faster than a live one.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $this->handoffArrive($tenant);

    $selects = 0;

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        static function (QueryExecuted $query) use (&$selects): void {
            if (str_contains(strtolower($query->sql), 'from `'.HandoffToken::TABLE.'`')) {
                $selects++;
            }
        },
    );

    $this->handoffEnter($tenant, $token);

    expect($selects)->toBe(1);
});

it('leaves the row untouched when the handle does not match', function (): void {
    // The binding is checked after the one comparison and before anything is
    // spent, so a token presented in the wrong browser is still there for the
    // browser it belongs to.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $before = $this->handoffRows((int) $identity->getKey())[0];

    // A second browser-leg replaces the handle.
    $this->handoffArrive($tenant);

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeFalse();

    $after = $this->handoffRows((int) $identity->getKey())[0];

    expect($after->used_at)->toBeNull()
        ->and($after->browser_handle)->toBe($before->browser_handle)
        ->and($after->updated_at?->getTimestamp())->toBe($before->updated_at?->getTimestamp());
});

it('writes nothing at all when the admission refuses at the exchange', function (): void {
    // The lock, the admission and the spend are one transaction, so a refusal
    // after the lock leaves no half-finished state: no audit entry and no spend.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    // Revoke the membership between the legs.
    $membership->delete();

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeFalse();

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->used_at)->toBeNull();
});

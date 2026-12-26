<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The signature counter (Phase 2 deliverable 5, decision 0021 section 5,
 * task T13).
 *
 * Three rules, and the third is the interesting one:
 *
 *  - a received counter above the stored one is accepted and written, by a
 *    compare-and-swap whose affected-row count is checked;
 *  - a received counter of zero is accepted only while the stored one is still
 *    zero, which is what lets always-zero platform authenticators work — Apple
 *    and Android passkeys among them — without opening a replay window;
 *  - a stored counter above zero with a received one that is not higher, **zero
 *    included**, is a regression: refused, and the one audited refusal in
 *    Phase 2.
 *
 * The regression is audited only after the signature has verified, which is a
 * property of where the library puts its counter check: `CheckCounter` is the
 * last step of the assertion ceremony, after `CheckSignature`. So reaching the
 * entry needs a valid signature over a live single-use challenge, which needs the
 * credential's private key — which is why this refusal is bounded where a wrong
 * code is not.
 *
 * Audit assertions count after $this->landlordAuditBaseline or a floor taken
 * inside the test, never an absolute count.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

beforeEach(function (): void {
    $this->enablePasskeys();
});

it('accepts a counter above the stored one and writes it', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->passkeyAssert($identityId, $authenticator, 7)->assertOk();

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(7);

    $this->passkeyAssert($identityId, $authenticator, 8)->assertOk();

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(8);
});

it('accepts zero while the stored counter is still zero', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    // The registration left it at zero, and an authenticator that does not count
    // reports zero every time. Refusing this would refuse the most common passkey
    // in existence.
    expect($this->passkeys($identityId)[0]->sign_count)->toBe(0);

    $this->passkeyAssert($identityId, $authenticator, 0)->assertOk();

    $factor = $this->passkeys($identityId)[0];

    expect($factor->sign_count)->toBe(0)
        // The use is still recorded, which is how the zero branch differs from
        // doing nothing.
        ->and($factor->last_used_at)->not->toBeNull();
});

it('refuses a regression and audits it, after the signature has verified', function (
    string $case,
    int $stored,
    int $received,
): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    // Put the stored counter above zero the way a real sign-in would.
    $this->passkeyAssert($identityId, $authenticator, $stored)->assertOk();

    expect($this->passkeys($identityId)[0]->sign_count)->toBe($stored);

    $floor = (int) DB::connection(LandlordMigrations::CONNECTION)->table(AuditEntry::TABLE)->max('id');

    $this->passkeyAssert($identityId, $authenticator, $received)
        ->assertStatus(422)
        ->assertJson(['ok' => false]);

    $entries = AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get()->all();

    // Three, and the list is asserted whole rather than filtered: the sign-out
    // and the password are the fixture's own, and spelling them out is what makes
    // "one regression entry and nothing else" a real claim.
    expect(array_map(static fn (AuditEntry $entry): string => (string) $entry->action, $entries))->toBe([
        SignInSession::AUDIT_ACTION_SIGNED_OUT,
        VerifyCredentials::AUDIT_ACTION_VERIFIED,
        VerifyPasskey::AUDIT_ACTION_COUNTER_REGRESSED,
    ]);

    $regression = $entries[2];

    expect($this->passkeys($identityId)[0]->sign_count)->toBe($stored)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse()
        ->and($regression->subject_type)->toBe(VerifyPasskey::AUDIT_SUBJECT)
        ->and($regression->subject_id)->toBe((string) $identityId)
        ->and($regression->tenant_id)->toBeNull()
        ->and($regression->context)->toBe(['second_factor' => VerifyPasskey::SECOND_FACTOR])
        ->and($case)->toBeString();
})->with([
    // Zero after a non-zero stored counter is a regression, not the zero-branch
    // exemption: a credential that has ever counted cannot stop counting.
    ['zero after counting', 4, 0],
    ['the same counter again', 4, 4],
    ['a lower counter', 4, 3],
]);

it('does not disable the credential when the counter regresses', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->passkeyAssert($identityId, $authenticator, 6)->assertOk();
    $this->passkeyAssert($identityId, $authenticator, 2)->assertStatus(422);

    // Disabling it would let one replayed assertion lock a real person out of
    // their own key (decision 0021 section 5). The next genuine assertion works.
    $this->passkeyAssert($identityId, $authenticator, 7)->assertOk();

    expect($this->passkeys($identityId))->toHaveCount(1)
        ->and($this->passkeys($identityId)[0]->sign_count)->toBe(7);
});

it('does not stop a hand-written UPDATE from un-spending the counter, and that is the gap', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->passkeyAssert($identityId, $authenticator, 12)->assertOk();

    // The gap, asserted as a gap. `identity_passkey` is not a protected table in
    // StatementPolicy, and there is no narrower MySQL grant until decision 0007's
    // second application account arrives in Phase 4, so a writer outside the
    // service can move the counter backwards. Nothing in task T13 claims
    // otherwise; this test exists so the day something closes it, the closure is a
    // failing assertion here rather than a discovery.
    DB::connection(LandlordMigrations::CONNECTION)
        ->table(PasskeyFactor::TABLE)
        ->where('identity_id', $identityId)
        ->update(['sign_count' => 0]);

    $this->passkeyAssert($identityId, $authenticator, 3)->assertOk();

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(3);
});

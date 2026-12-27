<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\HandoffLifetime;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Identity\HandoffTokens;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * MASTERPLAN Phase 2 acceptance check: "A handoff token cannot be used twice,
 * after expiry, by another user or on another tenant" (deliverable 3, decision
 * 0024, task T10).
 *
 * Four sentences, four sections, and one more for the thing that makes the third
 * of them true: the browser handle. Without the handle, "by another user" would
 * mean nothing at all — the token names its own identity, so there is no second
 * user to present it *as*. What there is, and what the check is really about, is
 * a second **browser**: somebody who obtains a token and gets a victim's browser
 * to spend it, which signs the victim into the attacker's practice. That is the
 * attack the binding closes, and it is tested here.
 *
 * Everything is driven through the published contract, because PR A registers no
 * route. See {@see HandoffFixtures} for what that does and does not exercise.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

it('signs somebody in on a practice host when every leg is honest', function (): void {
    // The happy path first, so that every refusal below is a refusal of
    // something that otherwise works.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $origin = $this->handoffStart($membership);

    expect($origin)->toBe('https://handoff.ots.test');

    $arrival = $this->handoffArrive($tenant);

    expect($arrival['origin'])->toBe('https://ots.test');

    $issued = $this->handoffIssue($arrival['handle']);

    expect($issued)->not->toBeNull()
        ->and($issued['origin'])->toBe('https://handoff.ots.test');

    $outcome = $this->handoffEnter($tenant, $issued['token']);

    expect($outcome['entered'])->toBeTrue()
        ->and($outcome['refusal_origin'])->toBeNull();
});

it('cannot be used twice', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();

    // A second browser-leg, so the refusal below is about the token and not about
    // a handle that has already been forgotten.
    $this->handoffArrive($tenant);

    $second = $this->handoffEnter($tenant, $token);

    expect($second['entered'])->toBeFalse()
        // A live handle, so this browser is sent back to the central host rather
        // than given the neutral page.
        ->and($second['refusal_origin'])->toBe('https://ots.test');

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->used_at)->not->toBeNull();
});

it('is spent by the database and not by a comparison', function (): void {
    // The conditional UPDATE is what makes the token single use: a SELECT and
    // then an UPDATE would let two concurrent POSTs share one token. Asserted on
    // the statement rather than through two requests, because the affected-row
    // count is the thing that decides and it is what a second caller sees.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffToken($membership, $tenant);

    $rows = $this->handoffRows((int) $identity->getKey());

    $tokens = app(HandoffTokens::class);

    expect($tokens->spend($rows[0]))->toBeTrue()
        // The same row object, as a second request would hold it: already spent,
        // so the statement affects nothing and the caller is refused.
        ->and($tokens->spend($rows[0]))->toBeFalse();
});

it('cannot be used after expiry', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    // One second past the window. The handle expires on the same clamp, so a
    // fresh browser-leg is needed to separate "the token died" from "the handle
    // died" — which is also what the refusal shape proves: a live handle, and a
    // refusal anyway.
    $this->travel(HandoffLifetime::DEFAULT_TTL + 1)->seconds();

    $this->handoffArrive($tenant);

    $outcome = $this->handoffEnter($tenant, $token);

    expect($outcome['entered'])->toBeFalse()
        ->and($outcome['refusal_origin'])->toBe('https://ots.test');

    // Unspent: the expiry is in the UPDATE's where clause, so the statement
    // affected nothing rather than spending a token it was going to refuse.
    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->used_at)->toBeNull();
});

it('can still be used one second before expiry', function (): void {
    // The other side of the boundary, so that the test above is not passing
    // because the window is zero.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $this->travel(HandoffLifetime::DEFAULT_TTL - 1)->seconds();

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();
});

it('cannot be used by another browser', function (): void {
    // The forced-sign-in attack. The attacker holds a real token, bound to the
    // handle their own browser was given, and gets a victim's browser to present
    // it: without the binding the victim is signed into the attacker's practice
    // and types patient records into a database the attacker reads.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    // A second browser-leg replaces the handle, so the token above is now bound
    // to a value nothing holds.
    $this->handoffArrive($tenant);

    $outcome = $this->handoffEnter($tenant, $token);

    expect($outcome['entered'])->toBeFalse();

    // And the token is **unspent**: a mismatch must not burn the token that
    // belongs to the browser it really was issued for.
    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->used_at)->toBeNull();
});

it('cannot be used with no browser handle at all', function (): void {
    // Which is every cross-site POST: under SameSite=Lax the practice host's
    // cookie is not sent on one, so there is no handle to compare. The answer is
    // the neutral not-found page — the same bytes a stranger gets — and nothing
    // is read or spent.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    session()->flush();

    $outcome = $this->handoffEnter($tenant, $token);

    expect($outcome['entered'])->toBeFalse()
        ->and($outcome['refusal_origin'])->toBeNull();

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->used_at)->toBeNull();
});

it('cannot be used on another tenant', function (): void {
    [$identity] = $this->totpSignedIn();

    $first = $this->handoffPractice('alpha');
    // Not `beta`, which is a reserved subdomain no practice can hold.
    $second = $this->handoffPractice('bravo');

    $membership = $this->handoffMembership($identity, $first);
    // A membership of the second practice too, so what refuses the exchange is
    // the practice the token names and not the absence of access to the other.
    $this->handoffMembership($identity, $second);

    $token = $this->handoffToken($membership, $first);

    // A legitimate browser-leg on the *other* practice, so the handle is live
    // there.
    $this->handoffArrive($second);

    $outcome = $this->handoffEnter($second, $token);

    expect($outcome['entered'])->toBeFalse()
        ->and($outcome['refusal_origin'])->toBe('https://ots.test');

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->used_at)->toBeNull();
});

it('refuses a token nobody issued, and says nothing about it', function (string $token): void {
    // Every one of these is the same answer as a spent token and an expired one:
    // the shape of the refusal depends on the handle and never on the token, so
    // an attacker cannot learn from it that a value they presented was real.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $this->handoffMembership($identity, $tenant);

    $this->handoffArrive($tenant);

    $outcome = $this->handoffEnter($tenant, $token);

    expect($outcome['entered'])->toBeFalse()
        ->and($outcome['refusal_origin'])->toBe('https://ots.test');
})->with([
    'nothing' => [''],
    'a well-formed token nobody holds' => [
        '0123456789abcdef01234567890123456789abcdef0123456789abcdef01',
    ],
    'not a token at all' => ['hello'],
    'a selector with no verifier' => ['0123456789abcdef0123'],
]);

it('writes no audit entry for a refused exchange', function (): void {
    // Like every other refused sign-in surface in Phase 2, and for the reason
    // task T9's MASTERPLAN row gives: an unauthenticated POST appending to an
    // append-only table that is never pruned by design is an unbounded growth
    // path. Task T18 owns the failed-attempt record and the rate limit that
    // bounds it.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $this->handoffMembership($identity, $tenant);

    $this->handoffArrive($tenant);

    $before = AuditEntry::query()->where('id', '>', $this->landlordAuditBaseline)->count();

    $this->handoffEnter($tenant, '0123456789abcdef01234567890123456789abcdef0123456789abcdef01');

    expect(AuditEntry::query()->where('id', '>', $this->landlordAuditBaseline)->count())->toBe($before);
});

it('does not create a row for a refused issue', function (): void {
    // A practice nobody belongs to. Nothing is written, so a refused leg 3 leaves
    // no token for anybody to find.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $other = $this->handoffPractice('elsewhere');

    $membership = $this->handoffMembership($identity, $tenant);

    // Leg 1 remembers the practice the membership names; the membership for the
    // other practice does not exist.
    expect($this->handoffStart($membership))->not->toBeNull();

    $arrival = $this->handoffArrive($tenant);

    // Take the membership away between legs 1 and 3, which is the gap the second
    // admission check exists for.
    $membership->delete();

    expect($this->handoffIssue($arrival['handle']))->toBeNull()
        ->and(HandoffToken::query()->count())->toBe(0)
        ->and($other->exists)->toBeTrue();
});

it('names the two audit actions the Phase 4 viewer lists as a pair', function (): void {
    // Pinned as strings, because the viewer, the documentation and an operator's
    // query all name them and a rename is a data migration.
    expect(HandoffTokens::AUDIT_ACTION_ISSUED)->toBe('identity.handoff_issued')
        ->and(SignInSession::AUDIT_ACTION_HANDOFF)->toBe('identity.handoff_exchanged');
});

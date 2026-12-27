<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\HandoffLifetime;
use OpenTibbStack\Core\Identity\HandoffSession;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The session state the handoff carries, and what it stops carrying (Phase 2
 * deliverable 3, decision 0024 sections 3 and 10, task T10).
 *
 * The browser handle is a secret while it is live: whoever learns one can bind a
 * token of their own to the browser that holds it, which is the forced sign-in
 * the binding exists to stop. So it gets all three protections a short-lived
 * credential gets — it expires on the token's own clamp, it is replaced on every
 * arrival, and it is forgotten on every exchange, accepted or refused — and each
 * of the three is asserted below.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

it('mints a handle and remembers where the browser came from', function (): void {
    $tenant = $this->handoffPractice();

    $this->handoffArrive($tenant, 'ots.test');

    $session = app(HandoffSession::class);

    expect($session->handle())->not->toBeNull()
        ->and($session->centralHost())->toBe('ots.test');
});

it('replaces the handle on every arrival', function (): void {
    // A browser that starts the handoff twice is bound by its second attempt,
    // and the handle it was given first stops working at that moment rather than
    // when it expires.
    $tenant = $this->handoffPractice();

    $first = $this->handoffArrive($tenant)['handle'];
    $second = $this->handoffArrive($tenant)['handle'];

    expect($second)->not->toBe($first)
        ->and(app(HandoffSession::class)->handle())->toBe($second);
});

it('expires the handle on the token lifetime', function (): void {
    // One clamp for both. A handle that outlived its token would be a secret
    // lying around for no reason, and one that died first would make a live
    // token unspendable.
    $tenant = $this->handoffPractice();

    $this->handoffArrive($tenant);

    $this->travel(HandoffLifetime::DEFAULT_TTL + 1)->seconds();

    expect(app(HandoffSession::class)->handle())->toBeNull();
});

it('keeps the handle one second before it expires', function (): void {
    $tenant = $this->handoffPractice();

    $handle = $this->handoffArrive($tenant)['handle'];

    $this->travel(HandoffLifetime::DEFAULT_TTL - 1)->seconds();

    expect(app(HandoffSession::class)->handle())->toBe($handle);
});

it('reads a stale handle as absent rather than comparing it', function (): void {
    // One answer for "there is none" and "there is one and it is too old", so a
    // caller cannot tell them apart and neither can anybody watching.
    $tenant = $this->handoffPractice();

    $handle = $this->handoffArrive($tenant)['handle'];

    $this->travel(HandoffLifetime::DEFAULT_TTL + 1)->seconds();

    expect(app(HandoffSession::class)->handleMatches($handle))->toBeFalse();
});

it('matches a live handle in constant time and refuses an empty one', function (): void {
    $tenant = $this->handoffPractice();

    $handle = $this->handoffArrive($tenant)['handle'];

    $session = app(HandoffSession::class);

    expect($session->handleMatches($handle))->toBeTrue()
        // A caller cannot pass an empty string and match a session that holds
        // nothing, because the held value is checked first.
        ->and($session->handleMatches(''))->toBeFalse();
});

it('forgets the handle after an accepted exchange', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue()
        ->and($this->handoffSessionHandle())->toBeNull();
});

it('forgets the handle after a refused exchange', function (): void {
    // A handle that survived a refusal would be a live secret somebody could
    // keep presenting tokens against.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $this->handoffMembership($identity, $tenant);

    $this->handoffArrive($tenant);

    $this->handoffEnter($tenant, '0123456789abcdef01234567890123456789abcdef0123456789abcdef01');

    expect($this->handoffSessionHandle())->toBeNull();
});

it('carries the factor time and method onto the practice session', function (): void {
    // For task T17, which owes the idle and absolute timeouts and
    // re-authentication: a practice session has to be able to say when the
    // factor was passed, and the factor was passed on another host minutes ago.
    // Nothing in task T10 reads them.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $before = now()->getTimestamp();

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();

    $pending = app(PendingSecondFactor::class);

    expect($pending->factorMethod())->toBe('totp')
        ->and($pending->factorPassedAt())->not->toBeNull()
        ->and($pending->factorPassedAt())->toBeLessThanOrEqual($before);
});

it('stores the factor facts on the token row rather than re-deriving them', function (): void {
    // The practice host has no pending session and never had one, so the two
    // facts have to travel. They are a timestamp and a slug naming which kind of
    // factor passed — never which credential, which device or which person.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffToken($membership, $tenant);

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows[0]->factor_method)->toBe('totp')
        ->and($rows[0]->factor_at)->not->toBeNull();
});

it('leaves one session when the same person hands off again', function (): void {
    // Nothing ended, the guard moved it: `Auth::login()` calls migrate(true),
    // which destroys the stored record and mints a new id while keeping the
    // data. So there is no sign-out entry and no second session.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $first = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $first)['entered'])->toBeTrue();

    $idBefore = session()->getId();

    $this->handoffStart($membership);
    $arrival = $this->handoffArrive($tenant);
    $second = $this->handoffIssue($arrival['handle']);

    expect($this->handoffEnter($tenant, $second['token'])['entered'])->toBeTrue()
        // Rotated, which is what stops a session id that existed before the
        // exchange from being the one that exists after it.
        ->and(session()->getId())->not->toBe($idBefore);
});

it('rotates the session id when somebody enters', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $before = session()->getId();

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue()
        ->and(session()->getId())->not->toBe($before);
});

it('does not rotate the session id when the exchange is refused', function (): void {
    // Rotating before the token is known to be good would hand an attacker a
    // cheap way to destroy somebody's practice session by posting nonsense.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $this->handoffMembership($identity, $tenant);

    $this->handoffArrive($tenant);

    $before = session()->getId();

    $this->handoffEnter($tenant, '0123456789abcdef01234567890123456789abcdef0123456789abcdef01');

    expect(session()->getId())->toBe($before);
});

it('forgets the remembered practice once a token is issued', function (): void {
    // So that a reload of the issue leg mints nothing: one choice of practice is
    // one token.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffStart($membership);

    $arrival = $this->handoffArrive($tenant);

    expect($this->handoffIssue($arrival['handle']))->not->toBeNull()
        ->and(app(HandoffSession::class)->tenantId())->toBeNull();

    // A second arrival, so the reload below has a live handle and is refused for
    // the right reason.
    $second = $this->handoffArrive($tenant);

    expect($this->handoffIssue($second['handle']))->toBeNull()
        ->and($this->handoffRows((int) $identity->getKey()))->toHaveCount(1);
});

it('keeps the remembered practice when the issue leg refuses', function (): void {
    // So that a person whose practice was briefly unreachable can press the
    // button again rather than starting over.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffStart($membership);

    // A handle that is not a handle: refused before anything is read.
    expect($this->handoffIssue('not-a-handle'))->toBeNull()
        ->and(app(HandoffSession::class)->tenantId())->toBe($tenant->getKey());
});

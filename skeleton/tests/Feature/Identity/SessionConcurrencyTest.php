<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * Two requests on one session, and a request that was already running when the
 * session ended (MASTERPLAN Phase 2 deliverable 13, task T17).
 *
 * ## What cannot be done here, and what is done instead
 *
 * The suite runs one request at a time in one process, so nothing here is
 * literally concurrent. What is asserted is the behaviour that **follows** from
 * how the pieces work, each step taken as its own request:
 *
 *  - `Illuminate\Session\Middleware\StartSession::saveSession()` writes the
 *    session on every request, with no dirty check, under whatever id the store
 *    holds. A request that was in flight when another ended the session therefore
 *    writes its own copy of the attributes back — including the stamps it read
 *    before the end. That is reproduced below by putting the stamps back and
 *    making another request.
 *  - The gate reads the stamps every time, so a session written back that way is
 *    refused again rather than revived. That is the claim worth proving: the end
 *    is not a flag somebody can lose, it is a comparison that is made again.
 *
 * The cost is one extra audit entry per request that meets an ended session,
 * which is stated rather than deduplicated: deduplicating would need a lock over
 * Redis on every host for a record whose only reader is an operator reading a log.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, StampsSessions::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

it('writes one entry per request that meets an expired session', function (): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $stamps = $this->sessionStamps();

    $baseline = (int) AuditEntry::query()->max('id');

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    $this->get('http://ots.test/account')->assertRedirect('/session-ended');

    // The second request, as it would arrive from a browser that had two tabs
    // open: it was built before the first one ended anything, so it carries the
    // same signed-in session and the same stamps.
    $this->signedInWithStamps(
        $identity,
        startedAt: $stamps['started_at'],
        seenAt: $stamps['seen_at'],
        version: $stamps['version'],
    );

    $this->get('http://ots.test/account')->assertRedirect('/session-ended');

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        ->and($entries[1]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        ->and($entries[0]->context)->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_IDLE])
        ->and($entries[1]->context)->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_IDLE]);
});

it('refuses a session that has been written back with its old stamps', function (): void {
    // The in-flight write-back, and the reason it does not matter: the gate
    // compares the stamps again rather than reading a flag that says the session
    // was ended.
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $version = $this->sessionStamps()['version'];

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // A request that was already running writes the old attributes back.
    $this->signedInWithStamps($identity, version: $version);

    $this->get('http://ots.test/account')->assertRedirect('/session-ended');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('does not lose a concurrent raise of the credential version', function (): void {
    // Decision 0023 section 6's rule, now reached by a second writer: the number
    // is raised in SQL with increment() over a constant column name and never
    // from a value loaded earlier in the request, so two raises land as two.
    [$identity] = $this->totpSignedIn();

    $before = $this->credentialVersion((int) $identity->id);

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // A second sign-out, from a session stamped with the number the first one
    // left behind — the other tab, a moment later.
    $this->signedInWithStamps($identity);

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect($this->credentialVersion((int) $identity->id))->toBe($before + 2);
});

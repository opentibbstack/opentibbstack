<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Tenancy\TenantCachePrefix;
use Tests\Support\HandoffFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;
use Tests\TestCase;

/*
 * Two practices, and a session ending in one of them (AGENTS.md rule 9,
 * MASTERPLAN Phase 2 deliverable 13, task T17).
 *
 * Rule 9: "Every feature that touches tenant data ships with a test proving
 * tenant A cannot see or change tenant B's data." Like the handoff before it,
 * this task touches no tenant data — the credential version, the identity row
 * and every audit entry are landlord rows, and the session is in Redis — but it
 * decides when a browser stops being inside a practice, so the question rule 9
 * asks of it is: does ending a session in practice A touch practice B?
 *
 * The isolation registry gains no entry, considered rather than forgotten: an
 * entry is for a per-tenant resource with a switch task, and sessions already
 * have one (`Tenancy\SwitchTenantSession`, with `SessionIsolationCase`). What is
 * asserted here is what this task adds on top of it.
 *
 * ## What cannot be expressed here
 *
 * A browser holding two practice sessions at once: the session store is one
 * attribute bag for the whole test, as `HandoffIsolationTest` already records. So
 * "A ends and B stays" is asserted through the things that are per practice and
 * per account — the audit entry's practice, the credential version, and whether a
 * second account's session survives — rather than by holding two cookies.
 */

uses(
    RollsBackLandlordRows::class,
    TotpFixtures::class,
    RecoveryFixtures::class,
    HandoffFixtures::class,
    StampsSessions::class,
);

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * All four legs over the real routes.
 *
 * Declared here rather than shared: a function at the top of one Pest file is
 * loaded only when that file is.
 */
function t17IsolationEnter(int $membershipId, string $practiceHost): ?string
{
    /** @var TestCase $test */
    $test = test();

    $test->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membershipId]);

    $arrive = $test->get('http://'.$practiceHost.'/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');

    parse_str((string) parse_url((string) $arrive->headers->get('Location'), PHP_URL_QUERY), $query);

    $handle = $query[HandoffController::HANDLE_PARAM] ?? null;

    if (! is_string($handle)) {
        return null;
    }

    $issue = $test->get('http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.$handle);

    $matched = preg_match(
        '/name="'.HandoffController::TOKEN_FIELD.'" value="([0-9a-f]{60})"/',
        (string) $issue->getContent(),
        $matches,
    );

    if ($matched !== 1) {
        return null;
    }

    $test->post('http://'.$practiceHost.'/practice/enter', [HandoffController::TOKEN_FIELD => $matches[1]]);

    return $matches[1];
}

it('ends a session in one practice and leaves the other practice untouched', function (): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $alpha = $this->handoffPractice('alpha');
    $bravo = $this->handoffPractice('bravo');

    $inAlpha = $this->handoffMembership($identity, $alpha);
    $inBravo = $this->handoffMembership($identity, $bravo);

    expect(t17IsolationEnter((int) $inAlpha->getKey(), 'alpha.ots.test'))->not->toBeNull();

    $version = $this->credentialVersion((int) $identity->id);
    $baseline = (int) AuditEntry::query()->max('id');

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    $this->get('http://alpha.ots.test/practice')->assertStatus(303);

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        // The practice on the entry is the one the session was in, and never the
        // other one.
        ->and($entries[0]->tenant_id)->toBe($alpha->getKey())
        ->and($entries[0]->tenant_id)->not->toBe($bravo->getKey())
        // Nothing about the account was revoked: an idle session in one practice
        // is not a statement about the account, so bravo's sessions are not its
        // business.
        ->and($this->credentialVersion((int) $identity->id))->toBe($version);

    // And bravo is reachable immediately afterwards, from a session signed in
    // again, which is what the person does next. The legs are spelled out rather
    // than run through the helper, so that a refusal names the leg that refused.
    Carbon::setTestNow();

    $this->signedInWithStamps($identity);

    $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => (int) $inBravo->getKey()])
        ->assertStatus(303);

    $arrive = $this->get('http://bravo.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');

    $arrive->assertStatus(303);

    parse_str((string) parse_url((string) $arrive->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($query[HandoffController::HANDLE_PARAM] ?? null)->toBeString();

    $issue = $this->get(
        'http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.$query[HandoffController::HANDLE_PARAM]
    );

    $issue->assertOk();

    expect(preg_match(
        '/name="'.HandoffController::TOKEN_FIELD.'" value="([0-9a-f]{60})"/',
        (string) $issue->getContent(),
        $matches,
    ))->toBe(1);

    $this->post('http://bravo.ots.test/practice/enter', [HandoffController::TOKEN_FIELD => $matches[1]]);

    $this->get('http://bravo.ots.test/practice')->assertOk();
});

it('names no other practice in the answer a practice host gives', function (): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $alpha = $this->handoffPractice('alpha');
    $this->handoffPractice('bravo');

    $membership = $this->handoffMembership($identity, $alpha);

    expect(t17IsolationEnter((int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    $response = $this->get('http://alpha.ots.test/practice');

    $location = (string) $response->headers->get('Location');

    // The redirect names the central host and nothing else: no practice name
    // (decision 0015), no subdomain of either practice, and no cause.
    expect($location)->toBe('https://ots.test/session-ended')
        ->and($location)->not->toContain('alpha')
        ->and($location)->not->toContain('bravo');
});

it('keeps one account out of another account\'s sessions', function (): void {
    // Raising one account's credential version is the whole of sign-out
    // everywhere, so the question rule 9 asks sideways is whether it reaches
    // anybody else.
    [$first] = $this->totpSignedIn('first');
    $firstVersion = $this->credentialVersion((int) $first->id);

    [$second] = $this->totpSignedIn('second');
    $secondVersion = $this->credentialVersion((int) $second->id);

    // The second account signs out everywhere.
    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect($this->credentialVersion((int) $second->id))->toBe($secondVersion + 1)
        ->and($this->credentialVersion((int) $first->id))->toBe($firstVersion);

    // And the first account's session — rebuilt with the stamps its own sign-in
    // left — is untouched by it.
    $this->signedInWithStamps($first, version: $firstVersion);

    $this->get('http://ots.test/account')->assertOk();
});

it('keeps a practice session in its own Redis key space', function (): void {
    // The property that makes "a session in alpha" a different object from "a
    // session in bravo" at all. Already proved by `SessionIsolationCase` for the
    // resource; asserted here because this task's whole mechanism assumes it.
    $alpha = $this->handoffPractice('alpha');
    $bravo = $this->handoffPractice('bravo');

    expect(TenantCachePrefix::forTenant($alpha))
        ->not->toBe(TenantCachePrefix::forTenant($bravo))
        ->and(TenantCachePrefix::isTenantPrefix(TenantCachePrefix::forTenant($alpha)))->toBeTrue();
});

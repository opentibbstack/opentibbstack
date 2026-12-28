<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Identity\SessionLifetime;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use Tests\Support\HandoffFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;
use Tests\TestCase;

/*
 * What a practice host does with a session that has just ended (MASTERPLAN Phase
 * 2 deliverable 13, decision 0026 section 4, task T17).
 *
 * Three answers, and keeping them apart is the whole of this file:
 *
 *  - a **stranger** gets the neutral not-found page, byte for byte as before.
 *    Decision 0024 section 5 is untouched for every state it describes;
 *  - a browser whose **own valid session** has just ended here is sent to the
 *    central host it came from, with one plain sentence. Reaching that state
 *    needs a spent single-use token bound to a handle this host minted, so it is
 *    not a state anybody arrives in by guessing a subdomain;
 *  - a browser carrying a **dead** session that asks for a route a stranger may
 *    use carries on as a stranger — which is what keeps the handoff working when
 *    yesterday's practice session is still in Redis.
 *
 * ## One session bag
 *
 * As in every handoff test, the central and practice sessions here are one
 * attribute bag rather than two cookies on two hosts, so "the central session"
 * and "the practice session" are the same store. What that costs is noted where
 * it matters; what it does not change is the gate, which reads the stamps
 * whatever wrote them.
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
 * Declared here rather than shared with `PracticeSignOutTest`: a function at the
 * top of one Pest file is loaded only when that file is, and a test depending on
 * another file having loaded first would pass or fail by run order.
 *
 * @return string|null The token that was spent, or null if a leg refused.
 */
function t17EnterPractice(int $membershipId, string $practiceHost, string $centralHost = 'ots.test'): ?string
{
    /** @var TestCase $test */
    $test = test();

    $test->post('http://'.$centralHost.'/handoff', [HandoffController::MEMBERSHIP_FIELD => $membershipId]);

    $arrive = $test->get(
        'http://'.$practiceHost.'/practice/enter?'.HandoffController::CENTRAL_PARAM.'='.$centralHost
    );

    parse_str((string) parse_url((string) $arrive->headers->get('Location'), PHP_URL_QUERY), $query);

    $handle = $query[HandoffController::HANDLE_PARAM] ?? null;

    if (! is_string($handle)) {
        return null;
    }

    $issue = $test->get('http://'.$centralHost.'/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.$handle);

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

it('carries the absolute deadline across the handoff rather than restarting it', function (): void {
    // An hour of total life and an hour of idle, so the session is never idle and
    // only the absolute limit can end it.
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 1);

    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $started = $this->sessionStamps()['started_at'];

    // Half an hour in, a practice is entered. If the practice host started its own
    // clock it would buy another hour from here.
    Carbon::setTestNow(Carbon::now()->addMinutes(30));

    expect(t17EnterPractice((int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    $this->get('http://alpha.ots.test/practice')->assertOk();

    expect($this->sessionStamps()['started_at'])->toBe($started);

    // And thirty-one minutes later it ends on the practice host, at the hour the
    // central sign-in started — not at the hour the handoff happened.
    Carbon::setTestNow(Carbon::now()->addMinutes(31));

    $this->get('http://alpha.ots.test/practice')->assertStatus(303);
});

it('sends a browser whose practice session ended to the central host it came from', function (): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    expect(t17EnterPractice((int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    $baseline = (int) AuditEntry::query()->max('id');

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    $response = $this->get('http://alpha.ots.test/practice');

    $response->assertStatus(303)
        ->assertRedirect('https://ots.test/session-ended')
        // No practice name, no subdomain, no cause and no identity travels with
        // it (decision 0015, decision 0024 section 8).
        ->assertHeaderMissing('X-Ots-Cause');

    expect((string) $response->headers->get('Location'))->not->toContain('alpha')
        ->and((string) $response->headers->get('Location'))->not->toContain('cause');

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        ->and($entries[0]->context)->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_IDLE])
        // The practice is on the entry: without it the one record of somebody's
        // session ending inside a practice would not name the practice.
        ->and($entries[0]->tenant_id)->toBe($tenant->getKey())
        ->and($entries[0]->actor_id)->toBe((int) $identity->id);
});

it('still gives a stranger the neutral page on a practice host', function (string $method, string $path): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    $this->handoffPractice('alpha');

    $baseline = (int) AuditEntry::query()->max('id');

    $response = $this->call($method, 'http://alpha.ots.test'.$path);

    // Byte for byte what the host gate answers an unknown host with, which is the
    // whole point: the gate does not end what is not there, and a stranger's
    // answer is not a new oracle.
    $response->assertNotFound()
        ->assertSee('This address does not exist', escape: false);

    expect(AuditEntry::query()->where('id', '>', $baseline)->count())->toBe(0)
        ->and($response->getContent())
        ->toBe(app(NeutralNotFound::class)->response(request())->getContent());
})->with([
    'the landing page' => ['GET', '/practice'],
    'the practice sign-out' => ['POST', '/practice/sign-out'],
]);

it('lets a browser with a dead practice session start the handoff again', function (): void {
    // The morning case. Yesterday's practice session is still in Redis, and
    // `GET /practice/enter` is declared `ots.practice:guest` — a route a stranger
    // may use — so the gate ends the dead session and the arrival leg answers as
    // it always does. Without this the handoff would fail every morning.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    expect(t17EnterPractice((int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    // Overnight.
    Carbon::setTestNow(Carbon::now()->addHours(10));

    $baseline = (int) AuditEntry::query()->max('id');

    $arrive = $this->get(
        'http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test'
    );

    // The arrival leg answers: a redirect back to the central host with a fresh
    // handle, and not the session-ended page.
    $arrive->assertStatus(303);

    expect((string) $arrive->headers->get('Location'))->toContain(HandoffController::HANDLE_PARAM)
        ->and((string) $arrive->headers->get('Location'))->not->toContain('session-ended');

    // The dead session was still ended and audited on the way through.
    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED);

    // And the whole flow then works from a fresh sign-in, which is what the
    // person does next.
    Carbon::setTestNow();

    [$second] = $this->totpSignedIn('second');

    $secondMembership = $this->handoffMembership($second, $tenant);

    expect(t17EnterPractice((int) $secondMembership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    $this->get('http://alpha.ots.test/practice')->assertOk();
});

it('lets a browser with a version-mismatched practice session start the handoff again', function (): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    expect(t17EnterPractice((int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    // An operator resets the account while the browser sits on the practice page.
    $this->staleByReset((int) $identity->id);

    $arrive = $this->get(
        'http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test'
    );

    $arrive->assertStatus(303);

    expect((string) $arrive->headers->get('Location'))->toContain(HandoffController::HANDLE_PARAM);
});

it('refuses a token that cannot say when its session began, before it is spent', function (): void {
    // A token minted by a release before the column existed. Signing somebody in
    // and ending them on the next request would burn a single-use token for a
    // session that never worked.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffStart($membership);

    $arrival = $this->handoffArrive($tenant);

    $token = $this->handoffIssue($arrival['handle']);

    expect($token)->not->toBeNull();

    $row = $this->handoffRows((int) $identity->id)[0];

    HandoffToken::query()->whereKey($row->getKey())->update(['session_started_at' => null]);

    $outcome = $this->handoffEnter($tenant, (string) $token['token']);

    expect($outcome['entered'])->toBeFalse();

    // Not spent: the refusal is before the transaction that spends it.
    $after = HandoffToken::query()->whereKey($row->getKey())->first();

    expect($after?->used_at)->toBeNull();
});

it('leaves an unspent token behind the account when it signs out everywhere', function (): void {
    // An unspent token dies with the sign-out, and it dies through a comparison
    // that already exists: `HandoffAdmission::permitsExchange()` compares the
    // number the row recorded at the issue against the row's number under the
    // lock, and `HandoffAdmissionTest` already proves that a mismatch refuses.
    // What is asserted here is that signing out everywhere is what makes them
    // differ.
    //
    // It is asserted on the rows rather than by exchanging the token, because
    // the two sessions in this suite are one attribute bag: signing out
    // invalidates the store, which takes the browser handle with it, so an
    // exchange afterwards would be refused for the handle and the test would pass
    // without the behaviour under test.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffStart($membership);

    $arrival = $this->handoffArrive($tenant);

    expect($this->handoffIssue($arrival['handle']))->not->toBeNull();

    $row = $this->handoffRows((int) $identity->id)[0];

    expect($row->credential_version)->toBe($this->credentialVersion((int) $identity->id));

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect($row->credential_version)->not->toBe($this->credentialVersion((int) $identity->id))
        ->and($this->handoffRowValues((int) $row->getKey())?->used_at)->toBeNull();
});

it('keeps the session stamps a handoff plants out of the token row and off the clock', function (): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    expect(t17EnterPractice((int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    $stamps = $this->sessionStamps();

    expect($stamps['started_at'])->toBeInt()
        ->and($stamps['seen_at'])->toBeInt()
        ->and($stamps['version'])->toBe($this->credentialVersion((int) $identity->id))
        // The stamp the practice session carries is the number the token row
        // recorded, which `HandoffAdmission` has just compared under the lock.
        ->and(session()->get(SessionLifetime::VERSION_KEY))->toBe($stamps['version']);
});

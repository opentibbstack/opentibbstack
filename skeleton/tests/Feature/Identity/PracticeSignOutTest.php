<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use OpenTibbStack\Core\Contracts\HandsOffToTenant;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\TenantHandoff;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\HandoffHosts;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;
use Tests\TestCase;

/*
 * Leaving a practice (Phase 2 deliverable 3, decision 0024 section 10, task T10
 * PR B).
 *
 * `HandsOffToTenant::leave()` is the method this pull request adds to the
 * contract, with Max's approval on 2026-12-27 while the contract is unreleased.
 * It is the other end of the handoff rather than a fifth leg: it ends **this
 * host's** session, audits it with the practice on the entry, and answers the
 * central origin to send the browser back to.
 *
 * ## The order is the whole method
 *
 * The central host is read and resolved **first**, because `signOut()`
 * invalidates the whole session store and takes that value with it. A sign-out
 * that read it afterwards would always answer the canonical host — and a browser
 * signed in on `ots.test` holds no session on `auth.ots.test`, so that is a
 * sign-out which drops somebody on a host where they are a stranger.
 *
 * The same fact is what the exchange has to write back: an exchange that finds
 * somebody else signed in on this host ends that session, which takes the stored
 * central host with it, so `TenantHandoff::enter()` stores it again from the
 * value it resolved before the exchange. The last test here is that case.
 *
 * ## One session, on one host
 *
 * Cookies are host-only and practice sessions sit in per-tenant Redis key
 * spaces, so somebody who has entered three practices holds four sessions and
 * this ends one. Sign-out everywhere needs a session index and is task T17's.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

/**
 * A second central host, beside the canonical one.
 *
 * Configuration rather than the environment, because the boot refusals have run
 * by the time a test body executes — the shape `Tests\Support\PasskeyFixtures`
 * uses. `ots.test` stays **first** and so stays canonical, which is what makes
 * `auth.ots.test` a host the fallback would not choose: a test that returned to
 * the canonical host by accident would pass without the behaviour under test.
 */
function t10bTwoCentralHosts(): void
{
    config(['ots.central_hosts' => 'ots.test,auth.ots.test']);

    // The hosts are a singleton, and so is everything built from them.
    foreach ([CentralHosts::class, HandoffHosts::class, TenantHandoff::class, HandsOffToTenant::class] as $singleton) {
        app()->forgetInstance($singleton);
    }
}

/**
 * All four legs over the real routes, from one central host.
 *
 * @return string|null The token that was spent, or null if a leg refused.
 */
function t10bEnterFrom(string $centralHost, int $membershipId, string $practiceHost): ?string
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

it('ends the practice session and sends the browser back to the canonical central host', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    expect(t10bEnterFrom('ots.test', (int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    $this->get('http://alpha.ots.test/practice')->assertOk();

    $this->post('http://alpha.ots.test/practice/sign-out')
        ->assertStatus(303)
        ->assertRedirect('https://ots.test/account')
        ->assertHeader('Referrer-Policy', HandoffController::NO_REFERRER);

    // The session really ended: the landing page is the neutral answer a
    // stranger gets, and not a redirect.
    $this->get('http://alpha.ots.test/practice')
        ->assertNotFound()
        ->assertHeaderMissing('Location');
});

it('sends the browser back to the central host it came from, not to the canonical one', function (): void {
    // A central session cookie is host-only, so somebody who signed in on
    // `auth.ots.test` has no session on `ots.test`. The canonical host is the
    // fallback and must not be the answer here.
    t10bTwoCentralHosts();

    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    expect(t10bEnterFrom('auth.ots.test', (int) $membership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    $this->post('http://alpha.ots.test/practice/sign-out')
        ->assertRedirect('https://auth.ots.test/account');
});

it('falls back to the canonical central host when the query named one nobody configured', function (): void {
    // The open-redirect check: a host somebody put in the query is not a
    // redirect target. It becomes the canonical central host at the arrival leg,
    // and that is what the session holds afterwards.
    t10bTwoCentralHosts();

    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membership->getKey()]);

    $arrive = $this->get('http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=evil.test');

    $arrive->assertStatus(303);

    expect($arrive->headers->get('Location'))->toStartWith('https://ots.test/handoff/issue?');

    parse_str((string) parse_url((string) $arrive->headers->get('Location'), PHP_URL_QUERY), $query);

    $issue = $this->get(
        'http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.$query[HandoffController::HANDLE_PARAM]
    );

    preg_match('/name="'.HandoffController::TOKEN_FIELD.'" value="([0-9a-f]{60})"/', (string) $issue->getContent(), $m);

    $this->post('http://alpha.ots.test/practice/enter', [HandoffController::TOKEN_FIELD => $m[1]]);

    $this->post('http://alpha.ots.test/practice/sign-out')
        ->assertRedirect('https://ots.test/account');
});

it('audits the sign-out under the departing account, carrying the practice', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    t10bEnterFrom('ots.test', (int) $membership->getKey(), 'alpha.ots.test');

    $floor = (int) AuditEntry::query()->max('id');

    $this->post('http://alpha.ots.test/practice/sign-out')->assertStatus(303);

    $entries = AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get();

    expect($entries)->toHaveCount(1);

    $entry = $entries->first();

    expect($entry?->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_OUT)
        ->and($entry?->subject_id)->toBe((string) $identity->getKey())
        // The first sign-out entries in OTS to carry a practice: without it the
        // one record of somebody leaving a practice would not name it.
        ->and($entry?->tenant_id)->toBe($tenant->getKey())
        ->and($entry?->actor_label)->toBe('identity:'.$identity->getKey());
});

it('keeps the central host across an exchange that signed somebody else out', function (): void {
    // The case correction 3 is about. An exchange that finds a different person
    // signed in on this host ends that session, and `invalidate()` takes the
    // stored central host with it — so without `TenantHandoff::enter()` writing
    // it back, the person who has just arrived would be signed out onto the
    // canonical host rather than onto the one they hold a session on.
    //
    // The arriving person's token is minted through the real issue service
    // rather than through the central screens, because the central and practice
    // sessions are one attribute bag in this suite: signing the second person in
    // centrally would clear the guard the first person holds, which is the
    // branch under test. In production the two are separate cookies on separate
    // hosts. See Tests\Support\HandoffFixtures.
    t10bTwoCentralHosts();

    [$arriving] = $this->totpSignedIn('arriving');
    [$leaving] = $this->totpSignedIn('leaving');

    $tenant = $this->handoffPractice('alpha');
    $leavingMembership = $this->handoffMembership($leaving, $tenant);
    $this->handoffMembership($arriving, $tenant);

    expect(t10bEnterFrom('auth.ots.test', (int) $leavingMembership->getKey(), 'alpha.ots.test'))->not->toBeNull();

    // A fresh arrival on the practice host, naming the same non-canonical
    // central host, and the arriving person's token bound to the handle it mints.
    $arrive = $this->get(
        'http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=auth.ots.test'
    );

    parse_str((string) parse_url((string) $arrive->headers->get('Location'), PHP_URL_QUERY), $query);

    $token = $this->handoffIssueFor($arriving, $tenant, (string) $query[HandoffController::HANDLE_PARAM]);

    expect($token)->not->toBeNull();

    $this->post('http://alpha.ots.test/practice/enter', [HandoffController::TOKEN_FIELD => $token])
        ->assertStatus(303);

    // The arriving person leaves, and goes back to the host they came from.
    $this->post('http://alpha.ots.test/practice/sign-out')
        ->assertRedirect('https://auth.ots.test/account');
});

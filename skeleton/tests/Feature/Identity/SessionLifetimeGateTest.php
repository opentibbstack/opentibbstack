<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Audit\Actor;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\SessionEnded;
use OpenTibbStack\Core\Identity\SessionLifetime;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * A session ends after a period without use, and after a fixed total time
 * however busy it is (MASTERPLAN Phase 2 deliverable 13, decision 0026 sections
 * 5 and 12, task T17).
 *
 * Every test here signs in through the real screens, so the stamps under test
 * are the ones a real sign-in wrote, and then moves the clock rather than
 * waiting. The deadlines are set through configuration in each test:
 * `skeleton/phpunit.xml` pins no `OTS_SESSION_` variable and Laravel loads
 * `.env` immutably, so a developer's own values would otherwise reach the suite.
 *
 * ## What is asserted about a stranger, everywhere
 *
 * Nothing changes for one. The gate reads `$request->user()`, and a request with
 * nobody signed in carries on untouched — no query, no end, no entry. That is
 * why `/sign-in` still answers a stranger identically and why the neutral page is
 * still what a practice host gives one (`PracticeSessionEndedTest`).
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, StampsSessions::class);

const T17_CENTRAL = 'http://ots.test';

/**
 * An identity model whose every query fails the way an unreachable landlord
 * fails.
 *
 * `SignOutTest` declares one of its own for the same purpose. It is not shared:
 * a class declared at the top of one Pest file is only loaded when that file is,
 * and a test that depended on another file having been loaded first would pass or
 * fail by run order.
 */
final class T17UnreachableIdentity extends Identity
{
    public function newQuery(): Builder
    {
        throw new QueryException(
            LandlordMigrations::CONNECTION,
            'select * from identities where id = ? limit 1',
            [1],
            new PDOException('SQLSTATE[HY000] [2002] No connection could be made'),
        );
    }
}

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * The entries written since a baseline, oldest first.
 *
 * @return list<AuditEntry>
 */
function t17Entries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

it('carries on while a session is inside both deadlines', function (): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    // Half an hour later, and again half an hour after that: each request counts
    // as activity, so the idle window starts again from each one. An hour of use
    // in half-hour steps is not an hour of idleness.
    Carbon::setTestNow(Carbon::now()->addMinutes(30));
    $this->get(T17_CENTRAL.'/account')->assertOk();

    Carbon::setTestNow(Carbon::now()->addMinutes(30));
    $this->get(T17_CENTRAL.'/account')->assertOk();

    expect(t17Entries($baseline))->toBe([])
        ->and($this->app->make('auth')->guard()->check())->toBeTrue();
});

it('ends a session that has gone unused for longer than the idle limit', function (): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    Carbon::setTestNow(Carbon::now()->addMinutes(61));

    $this->get(T17_CENTRAL.'/account')->assertRedirect('/session-ended');

    $entries = t17Entries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id)
        ->and($entries[0]->tenant_id)->toBeNull()
        ->and($entries[0]->context)->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_IDLE])
        // Pinned to the account: nothing is signed in by the time the entry is
        // written, so without the pin a person's session ending would be a
        // `system` entry (decision 0022 section 3).
        ->and($entries[0]->actor_type)->toBe(ActorType::User)
        ->and($entries[0]->actor_id)->toBe((int) $identity->id)
        ->and($entries[0]->actor_label)->toBe(Actor::USER_LABEL_PREFIX.$identity->id);

    // And it is really gone, not merely refused once.
    expect($this->app->make('auth')->guard()->check())->toBeFalse();

    $this->get(T17_CENTRAL.'/account')->assertRedirect('/sign-in');
});

it('ends a session at the idle limit exactly', function (): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    $this->totpSignedIn();

    // The boundary is inclusive: at exactly the limit the session has gone
    // unused for the whole window, and a window that ends one second later would
    // be a window nobody wrote down.
    Carbon::setTestNow(Carbon::now()->addMinutes(5));

    $this->get(T17_CENTRAL.'/account')->assertRedirect('/session-ended');
});

it('ends a session after the absolute limit however busy it has been', function (): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 1);

    [$identity] = $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    // Used every twenty minutes, so it is never idle — and still ends.
    Carbon::setTestNow(Carbon::now()->addMinutes(20));
    $this->get(T17_CENTRAL.'/account')->assertOk();

    Carbon::setTestNow(Carbon::now()->addMinutes(20));
    $this->get(T17_CENTRAL.'/account')->assertOk();

    Carbon::setTestNow(Carbon::now()->addMinutes(21));
    $this->get(T17_CENTRAL.'/account')->assertRedirect('/session-ended');

    $entries = t17Entries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        ->and($entries[0]->context)
        ->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_ABSOLUTE])
        ->and($entries[0]->actor_id)->toBe((int) $identity->id);
});

it('does not let activity move the absolute deadline', function (): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 1);

    $this->totpSignedIn();

    $started = $this->sessionStamps()['started_at'];

    Carbon::setTestNow(Carbon::now()->addMinutes(30));
    $this->get(T17_CENTRAL.'/account')->assertOk();

    // The one stamp nothing may move. The idle stamp has moved with the request;
    // this one has not.
    expect($this->sessionStamps()['started_at'])->toBe($started)
        ->and($this->sessionStamps()['seen_at'])->toBeGreaterThan($started);
});

it('ends a session whose credential version no longer matches the row', function (): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    // An operator sets a new password while this browser is signed in. Nothing
    // about the session has expired.
    $this->staleByPasswordChange((int) $identity->id);

    // A real request builds a fresh guard and resolves the account through the
    // user provider; inside one test the guard is memoised, so this is what makes
    // the next request read the row rather than the model the sign-in handed over.
    $this->forgetResolvedGuards();

    $this->get(T17_CENTRAL.'/account')->assertRedirect('/session-ended');

    $entries = t17Entries($baseline);

    // The password change audits itself first; the session's end is the last
    // entry.
    $ends = array_values(array_filter(
        $entries,
        static fn (AuditEntry $entry): bool => $entry->action === SignInSession::AUDIT_ACTION_SESSION_ENDED,
    ));

    expect($ends)->toHaveCount(1)
        ->and($ends[0]->context)
        ->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_CREDENTIAL_VERSION])
        ->and($ends[0]->actor_id)->toBe((int) $identity->id)
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('reports a revoked session as revoked even when it is also idle', function (): void {
    // The order of the four causes is the order they are reported in, and this
    // is the pair that matters: a session that is both stale and idle has to be
    // recorded as stale, or the one entry proving that an operator's reset
    // reached a signed-in session would read as somebody wandering off.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 1);

    [$identity] = $this->totpSignedIn();

    $this->staleByReset((int) $identity->id);

    $this->forgetResolvedGuards();

    $baseline = (int) AuditEntry::query()->max('id');

    Carbon::setTestNow(Carbon::now()->addHours(2));

    $this->get(T17_CENTRAL.'/account')->assertRedirect('/session-ended');

    $entries = t17Entries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->context)
        ->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_CREDENTIAL_VERSION]);
});

it('refuses a signed-in session that carries no stamp at all', function (): void {
    // Every session signed in before this release, and every session a client
    // has taken a stamp out of. Fail closed, one answer for every cause —
    // `CredentialVersion`'s rule, applied to a signed-in session.
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    session()->forget(SessionLifetime::STARTED_AT_KEY);

    $this->get(T17_CENTRAL.'/account')->assertRedirect('/session-ended');

    $entries = t17Entries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->context)
        ->toBe([SignInSession::CAUSE_CONTEXT_KEY => SignInSession::CAUSE_UNSTAMPED])
        ->and($entries[0]->actor_id)->toBe((int) $identity->id);
});

it('refuses a session missing any one of the three stamps', function (string $key): void {
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    $this->totpSignedIn();

    session()->forget($key);

    $this->get(T17_CENTRAL.'/account')->assertRedirect('/session-ended');
})->with([
    'started at' => SessionLifetime::STARTED_AT_KEY,
    'seen at' => SessionLifetime::SEEN_AT_KEY,
    'version' => SessionLifetime::VERSION_KEY,
]);

it('leaves a stranger alone on every declaration', function (string $path): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 1);

    $baseline = (int) AuditEntry::query()->max('id');

    // No session at all: the gate reads no user, ends nothing and writes nothing.
    $this->get(T17_CENTRAL.$path)->assertStatus($path === '/account' ? 302 : 200);

    expect(t17Entries($baseline))->toBe([]);
})->with([
    'public' => '/',
    'guest' => '/sign-in',
    'needs an identity' => '/account',
]);

it('answers a request that expects JSON with 401 and the same sentence', function (): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    $this->totpSignedIn();

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    // A redirect to an HTML page is not an answer an API client can use, and the
    // wording must not differ by client.
    $this->getJson(T17_CENTRAL.'/account')
        ->assertStatus(401)
        ->assertExactJson(['message' => SessionEnded::MESSAGE]);
});

it('answers a POST with a 303 so the browser follows it with a GET', function (): void {
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity, $secret] = $this->totpSignedIn();

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    // A 302 is permitted to repeat the method, and repeating a POST against a
    // static page would turn a timed-out form submission into a 405.
    $this->post(T17_CENTRAL.'/handoff')
        ->assertStatus(303)
        ->assertRedirect('/session-ended');

    expect((int) $identity->id)->toBeGreaterThan(0)
        ->and($secret)->not->toBeEmpty();
});

it('ends a dead session on a public route and still serves the page', function (): void {
    // A dead session must not block a page a stranger may use. The end happens;
    // the request carries on as a stranger, because `ots.public` admits one.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    [$identity] = $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    $this->get(T17_CENTRAL.'/')->assertOk();

    $entries = t17Entries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSION_ENDED)
        ->and($entries[0]->actor_id)->toBe((int) $identity->id)
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('serves the sign-in screen to a browser whose session has just died', function (): void {
    // `ots.central:guest` admits somebody with no identity, so the screen answers
    // rather than bouncing the browser to a page about a session it no longer has.
    $this->withDeadlines(idleMinutes: 5, absoluteHours: 12);

    $this->totpSignedIn();

    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    $this->get(T17_CENTRAL.'/sign-in')->assertOk()->assertSee('Sign in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('does not end a session when the identity row cannot be read', function (): void {
    // An outage is not a reason to sign people out, and a session ended for a
    // cause nobody can read is a session nobody can get back. The existing 503
    // page answers, and nothing of the driver's message reaches it.
    $this->withDeadlines(idleMinutes: 60, absoluteHours: 12);

    $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    config(['auth.providers.users.model' => T17UnreachableIdentity::class]);

    $this->app->make('auth')->forgetGuards();

    $response = $this->get(T17_CENTRAL.'/account');

    $response->assertStatus(503)
        ->assertHeader('Retry-After', '60')
        ->assertDontSee('SQLSTATE', escape: false)
        ->assertDontSee('2002', escape: false);

    config(['auth.providers.users.model' => Identity::class]);

    $this->app->make('auth')->forgetGuards();

    // Nothing was audited and nothing was ended: the session is still there once
    // the database is.
    expect(t17Entries($baseline))->toBe([]);

    $this->get(T17_CENTRAL.'/account')->assertOk();
});

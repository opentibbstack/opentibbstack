<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Audit\Actor;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Signing out a session that really was signed in (Phase 2 deliverable 5,
 * decision 0022, task T14).
 *
 * Task T9 shipped sign-out while nothing could be signed in: it ended the
 * pending state and audited it. From task T14 a sign-out may also have to clear
 * the guard, and the whole of it moved into
 * `OpenTibbStack\Core\Identity\SignInSession`, which is the one class allowed to
 * touch the guard. The pending-only case is unchanged and is still asserted in
 * `SignInTest` and `PendingWindowTest`.
 *
 * ## The order is the security property
 *
 * `SessionGuard::logout()` calls `user()` first, and `user()` resolves the
 * account through the user provider — a `SELECT` on the landlord database, run
 * before anything is cleared. So a landlord that cannot be reached throws *out
 * of the guard*, and a sign-out written the obvious way round would leave a
 * signed-in session standing: the one outcome a sign-out must not have. The id
 * is therefore captured first, the session is invalidated second, and the guard
 * is called third, by which time its own session key has gone with everything
 * else and `user()` reaches no database at all.
 *
 * The last test here pulls the landlord lookup down to prove it. It does not
 * call `DB::purge()` — `RollsBackLandlordRows` cannot survive that — it points
 * the user provider at a model whose every query throws, which is what the guard
 * meets when the database is unreachable.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

/**
 * An identity model whose every query fails the way an unreachable landlord
 * fails.
 *
 * Declared here rather than as a fixture class: it exists for one test, and a
 * model that cannot be queried has no other use.
 */
final class T14UnreachableIdentity extends Identity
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

it('signs a signed-in person out and audits it under the account', function (): void {
    [$identity] = $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    // Two entries from task T17, and they are two facts rather than one said
    // twice: the account's sessions were revoked everywhere, and then this
    // session ended. The revocation is asserted in full in
    // `SignOutEverywhereTest`; what matters here is that the sign-out entry this
    // test has always been about is unchanged and still carries the account.
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SESSIONS_REVOKED)
        ->and($entries[1]->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_OUT)
        ->and($entries[1]->subject_id)->toBe((string) $identity->id)
        ->and($entries[1]->tenant_id)->toBeNull()
        // Signed in, so the account is the actor — and the id was captured
        // before the guard was cleared, which is the only reason it can be.
        ->and($entries[1]->actor_type)->toBe(ActorType::User)
        ->and($entries[1]->actor_id)->toBe((int) $identity->id)
        ->and($entries[1]->actor_label)->toBe(Actor::USER_LABEL_PREFIX.$identity->id);

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('leaves nothing of the session behind', function (): void {
    $this->totpSignedIn();

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // invalidate() flushes everything, which is what ends the session: the two
    // keys a completed sign-in keeps go with it, so a signed-out browser cannot
    // say which factor opened the session it no longer has.
    expect(session()->has(PendingSecondFactor::FACTOR_AT_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::FACTOR_METHOD_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();

    // And the landing page is not reachable any more.
    $this->get('http://ots.test/account')->assertRedirect('/sign-in');
});

it('ends a signed-in session from a fresh sign-in attempt, and audits that too', function (): void {
    [$identity] = $this->totpSignedIn();

    $baseline = (int) AuditEntry::query()->max('id');

    // A wrong password from a signed-in browser. The previous session must not
    // survive it, and from task T14 its end is audited rather than silent — the
    // attempt is authenticated, so this is not the unbounded growth path a
    // refused anonymous attempt would be.
    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => 'the wrong passphrase',
    ])->assertStatus(422);

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(SignInSession::AUDIT_ACTION_SIGNED_OUT)
        ->and($entries[0]->actor_id)->toBe((int) $identity->id)
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('ends the session even when the landlord database cannot be reached', function (): void {
    $this->totpSignedIn();

    // The guard has the account in memory from the request that signed it in, so
    // the guards are forgotten first: a fresh one has to resolve the account from
    // the session, through the user provider, which is where the query is.
    config(['auth.providers.users.model' => T14UnreachableIdentity::class]);

    $this->app->make('auth')->forgetGuards();

    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    // The probe that this test is not passing vacuously. If the guards had not
    // really been forgotten, or the swapped model had not really been used, the
    // id would have been read and an `identity.signed_out` entry would be here:
    // the landlord connection itself is fine, only the account lookup is broken.
    // No entry means the lookup threw and was answered with null, which is the
    // path under test.
    expect(AuditEntry::query()->where('id', '>', $baseline)->count())->toBe(0);

    // The session is gone, which is the whole claim: a throw out of the guard
    // must not leave a signed-in session standing. No entry is written, because
    // the id could not be read and the audit INSERT runs on the connection that
    // has just failed anyway.
    config(['auth.providers.users.model' => Identity::class]);

    $this->app->make('auth')->forgetGuards();

    expect(session()->has(PendingSecondFactor::FACTOR_AT_KEY))->toBeFalse();

    $this->get('http://ots.test/account')->assertRedirect('/sign-in');
});

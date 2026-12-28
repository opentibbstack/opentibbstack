<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\KnownBrowser;
use OpenTibbStack\Core\Identity\KnownBrowsers;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * A browser that has signed in here before keeps its own allowance (MASTERPLAN
 * Phase 2 deliverable 14, decision 0027, task T18).
 *
 * The problem this closes: a stranger who knows nothing but somebody's address
 * can fill that address's shared ladder and keep it full. The worst that does is
 * make the address wait — a wait is all this release has — but a wait is still
 * somebody unable to start work. A browser that has **completed** a sign-in for
 * the account is charged against a ladder of its own.
 *
 * ## A handle is not a person
 *
 * A practice computer is shared, so one cookie value may carry rows for several
 * identities and the ladder is chosen by the **pair**. Two people at one machine
 * never share a ladder and neither can fill the other's.
 *
 * ## How a cookie round-trips here
 *
 * Laravel's test client does not feed a response's cookies back into the next
 * request, so each test reads the handle the server stored and sends it with
 * `withCookie()`, which encrypts it exactly as the browser's copy is encrypted.
 * The response really did carry it: the first test asserts that before anything
 * else relies on it.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs.
 */

uses(
    RollsBackLandlordRows::class,
    StampsSessions::class,
    TotpFixtures::class,
    RequiresRedis::class,
    ClearsLoginLimits::class,
);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
});

/**
 * The handle stored for one account, or the empty string.
 */
function t18Handle(int $identityId): string
{
    $handle = KnownBrowser::query()
        ->where('identity_id', $identityId)
        ->orderByDesc('id')
        ->value('handle');

    return is_string($handle) ? $handle : '';
}

/**
 * Six wrong passwords for one address, which fills that ladder's free allowance
 * and starts its first wait.
 */
function t18FillPasswordLadder(string $local): void
{
    foreach (range(1, 6) as $ignored) {
        test()->post('http://ots.test/sign-in', [
            'email' => $local.'@example.invalid',
            'password' => 'not the password',
        ]);
    }
}

it('remembers the browser a completed sign-in happened on', function (): void {
    [$identity] = $this->totpSignedIn('remembered');

    $rows = KnownBrowser::query()->where('identity_id', $identity->id)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()?->handle)->toMatch('/\A[0-9a-f]{32}\z/');

    // The row is hidden from every array and JSON form of the model, because the
    // handle is a secret while its rows are live (decision 0024 section 3's rule
    // for the handoff's browser handle).
    expect($rows->first()?->toArray())->not->toHaveKey('handle');
});

it('writes nothing for a sign-in that never completes', function (): void {
    // A verified password is not a signed-in person. A browser remembered on a
    // password alone would be an allowance a stolen password buys.
    $identity = $this->totpPendingIdentity('pendingonly');

    expect(KnownBrowser::query()->where('identity_id', $identity->id)->count())->toBe(0);
});

it('does not let a stranger filling the shared ladder delay the owner', function (): void {
    [$identity] = $this->totpSignedIn('owner');

    $handle = t18Handle((int) $identity->id);

    expect($handle)->not->toBe('');

    // A stranger, meaning a browser carrying no handle: six wrong passwords,
    // which fills the shared ladder and starts its wait.
    t18FillPasswordLadder('owner');

    $this->post('http://ots.test/sign-in', [
        'email' => 'owner@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(429);

    // The owner's own machine is charged against its own ladder and is refused on
    // the password rather than made to wait.
    $this->withCookie(KnownBrowsers::COOKIE, $handle);

    $this->post('http://ots.test/sign-in', [
        'email' => 'owner@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(422);
});

it('gives two people on one browser a ladder each', function (): void {
    [$first] = $this->totpSignedIn('deskone');

    $handle = t18Handle((int) $first->id);

    expect($handle)->not->toBe('');

    // The second person signs in on the same machine. The handle is live, so it
    // is reused and a second row is written beside the first.
    $this->withCookie(KnownBrowsers::COOKIE, $handle);

    [$second] = $this->totpSignedIn('desktwo');

    expect(t18Handle((int) $second->id))->toBe($handle)
        ->and(KnownBrowser::query()->where('handle', $handle)->count())->toBe(2);

    // Six wrong passwords for the first person, from this machine, fill **that
    // pair's** ladder.
    t18FillPasswordLadder('deskone');

    $this->post('http://ots.test/sign-in', [
        'email' => 'deskone@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(429);

    // And the second person, at the same keyboard, still has their whole
    // allowance.
    $this->post('http://ots.test/sign-in', [
        'email' => 'desktwo@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(422);
});

it('ignores a cookie whose row has aged out', function (): void {
    [$identity] = $this->totpSignedIn('aged');

    $handle = t18Handle((int) $identity->id);

    // Ninety days is enforced on the server from `last_seen_at`, not by trusting
    // the cookie's own expiry: a browser keeps sending a cookie long after it
    // stops meaning anything.
    KnownBrowser::query()
        ->where('identity_id', $identity->id)
        ->update(['last_seen_at' => now()->subDays(KnownBrowser::LIFETIME_DAYS + 1)]);

    $this->withCookie(KnownBrowsers::COOKIE, $handle);

    t18FillPasswordLadder('aged');

    // The stale handle buys nothing: this is the shared ladder, and it is full.
    $this->post('http://ots.test/sign-in', [
        'email' => 'aged@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(429);
});

it('ignores a cookie value nobody issued', function (): void {
    $this->totpIdentity('forged');

    $this->withCookie(KnownBrowsers::COOKIE, str_repeat('ab', 16));

    t18FillPasswordLadder('forged');

    // A handle matching no row is the same as no handle at all. Otherwise minting
    // cookie values would be a way to buy allowances.
    $this->post('http://ots.test/sign-in', [
        'email' => 'forged@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(429);
});

it('keeps at most ten browsers per account', function (): void {
    [$identity, $secret] = $this->totpSignedIn('capped');

    $identityId = (int) $identity->id;

    // Fourteen more completed sign-ins, each from a browser carrying a handle of
    // its own. Every one is a real sign-in: the clock moves a step between them so
    // that the code is fresh and the replay rule accepts it, which is what makes
    // `complete()` succeed and the browser be remembered. Without that the rows
    // would never be written and this test would pass by proving nothing.
    foreach (range(1, KnownBrowser::MAXIMUM_PER_IDENTITY + 4) as $index) {
        $this->travel(31)->seconds();

        $this->withCookie(KnownBrowsers::COOKIE, str_pad((string) $index, 32, '0', STR_PAD_LEFT));

        $this->post('http://ots.test/sign-out');
        $this->totpSignIn('capped');
        $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret)])->assertOk();
        $this->post('http://ots.test/sign-in/continue')->assertRedirect('http://ots.test/account');
    }

    // Fifteen browsers signed in; ten rows survive, newest by `last_seen_at`.
    expect(KnownBrowser::query()->where('identity_id', $identityId)->count())
        ->toBe(KnownBrowser::MAXIMUM_PER_IDENTITY);
});

it('forgets every remembered browser when an operator sets a new password', function (): void {
    [$identity] = $this->totpSignedIn('newpassword');

    $identityId = (int) $identity->id;

    expect(KnownBrowser::query()->where('identity_id', $identityId)->count())->toBe(1);

    app(SetIdentityPassword::class)->set($identityId, 'a different long password');

    // A browser remembered under the previous credential proves nothing about who
    // holds this one.
    expect(KnownBrowser::query()->where('identity_id', $identityId)->count())->toBe(0);
});

it('clears the shared ladder when an operator sets a new password', function (): void {
    $identity = $this->totpIdentity('unblocked');

    t18FillPasswordLadder('unblocked');

    $this->post('http://ots.test/sign-in', [
        'email' => 'unblocked@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(429);

    // Handing somebody a new password while their ladder is still full would be
    // handing them a password they cannot use.
    app(SetIdentityPassword::class)->set((int) $identity->id, 'a different long password');

    $this->post('http://ots.test/sign-in', [
        'email' => 'unblocked@example.invalid',
        'password' => 'a different long password',
    ])->assertStatus(302);
});

<?php

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\CompletesSignIn;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Finishing the sign-in (Phase 2 deliverable 5, decision 0022, task T14).
 *
 * What this file proves: a pending session that has passed a factor becomes a
 * signed-in one, and refuses to when any of the facts it was opened on has
 * stopped being true. Tasks T9, T12 and T13 all stop one step short of this, and
 * every assertion they wrote that nobody is signed in is still in those files
 * and still passes — a passed factor marks the session and nothing more.
 *
 * The five refusals answer identically: the sign-in screen, which is the same
 * answer a stranger gets. The attempt is ended rather than left standing,
 * because a refusal leaves a *pass* in the session and a pass is what decision
 * 0021 section 6 permits enrolling a further factor on.
 *
 * Passwords here are committed fixtures and are credentials for nothing, and
 * addresses are under a reserved example domain.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

it('signs somebody in when they ask to continue', function (): void {
    [$identity] = $this->totpEnrolled();

    // Up to here nobody is signed in, which is what tasks T12 and T13 assert.
    expect($this->app->make('auth')->guard()->check())->toBeFalse();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    expect($this->app->make('auth')->guard()->check())->toBeTrue()
        ->and($this->app->make('auth')->guard()->id())->toBe((int) $identity->id);
});

it('keeps the factor and its time, and throws the pending state away', function (): void {
    $this->totpEnrolled();

    $passedAt = session()->get(PendingSecondFactor::SECOND_FACTOR_KEY);

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    // Kept under its own key, because task T17 needs it for re-authentication
    // and the Phase 4 dashboard needs it for "which factor answered". Not under
    // the pending key, whose reader applies a window and an identity binding
    // that a signed-in session has nothing to bind to.
    expect(session()->get(PendingSecondFactor::FACTOR_AT_KEY))->toBe($passedAt)
        ->and(session()->get(PendingSecondFactor::FACTOR_METHOD_KEY))->toBe('totp');

    foreach ([
        PendingSecondFactor::IDENTITY_KEY,
        PendingSecondFactor::SINCE_KEY,
        PendingSecondFactor::SECOND_FACTOR_KEY,
        PendingSecondFactor::SECOND_FACTOR_METHOD_KEY,
        PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY,
    ] as $key) {
        expect(session()->has($key))->toBeFalse();
    }
});

it('rotates the session id when the guard is called', function (): void {
    $this->totpEnrolled();

    $before = session()->getId();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    // SessionGuard::login() calls regenerate(true), which destroys the stored
    // record and mints a new id. Fixation again, at the moment the session gains
    // its privilege rather than only when the password was accepted.
    expect(session()->getId())->not->toBe($before);
});

it('refuses a session that has not passed a factor', function (): void {
    // A pending session with a verified password and nothing further. The page
    // is served to it — saying "you have not finished" would be a second shape
    // of answer — and the server refuses the request itself.
    $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/second-factor')->assertOk();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        // The attempt is ended, not left standing.
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});

it('refuses a pass that has gone stale', function (): void {
    $this->totpEnrolled();

    $this->travel(PendingSecondFactor::WINDOW_SECONDS + 1)->seconds();

    // The route itself refuses first — ots.central:pending reads isPending() —
    // which is the same redirect, from one step earlier.
    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('refuses a pass earned by another identity', function (): void {
    // Decision 0021 section 6: a pass belongs to the sign-in that earned it. The
    // session key is written by hand here, which is the only way to reach the
    // case — beginning a pending session forgets the pass — and it is exactly
    // the shape a browser would carry if the forgetting were ever dropped.
    $this->totpEnrolled('first');

    $this->totpPendingIdentity('second');

    session()->put(PendingSecondFactor::SECOND_FACTOR_KEY, now()->getTimestamp());
    session()->put(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY, 'totp');
    session()->put(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY, -1);

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('refuses an identity whose password has been taken away', function (): void {
    // The case task T14's operator reset creates, and the reason the row is
    // re-read: a pending session can outlive the facts it was opened on by up to
    // ten minutes.
    [$identity] = $this->totpEnrolled();

    // Read back first: the instance the fixture returns came from
    // `CreateIdentity`, which writes a null password, so nulling it on that
    // object would be no change at all and would issue no UPDATE.
    $stored = Identity::query()->whereKey($identity->id)->first();

    expect($stored?->password)->toBeString();

    $stored?->forceFill(['password' => null])->save();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and(Identity::query()->whereKey($identity->id)->first()?->password)->toBeNull();
});

it('refuses an identity that no longer holds a confirmed factor', function (): void {
    // MFA is mandatory for practice users and platform admins, so an account
    // whose last factor went away between the pass and the Continue must not
    // complete on the strength of the pass it has already earned.
    [$identity] = $this->totpEnrolled();

    TotpFactor::query()->where('identity_id', $identity->id)->delete();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('refuses an identity whose row is gone', function (): void {
    [$identity] = $this->totpEnrolled();

    // The factor first: the foreign key restricts on delete, which is the
    // identity_totp migration's deliberate choice.
    TotpFactor::query()->where('identity_id', $identity->id)->delete();
    Identity::query()->whereKey($identity->id)->delete();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('refuses an account type that may not sign in', function (): void {
    // A third-party account cannot reach a pending session through the screens
    // at all: `VerifyCredentials` refuses it at the password, which is the first
    // of the two checks. This test is about the second one, so the state it
    // could never legitimately hold is built by hand — the account type is set
    // once and cannot be moved on an enrolled account, so there is no other
    // route to the case. What it proves is that the rule is asked again at the
    // guard, from the one class that holds it (decision 0020's rule for coders).
    $identity = app(CreateIdentity::class)->create('third@example.invalid', AccountType::ThirdParty);

    app(SetIdentityPassword::class)->set((int) $identity->id, 'correct horse battery');

    $factor = new TotpFactor;

    $factor->forceFill([
        'identity_id' => $identity->id,
        'key_ref' => null,
        'secret' => app(Totp::class)->newSecret(),
        'confirmed_at' => now(),
        'last_step' => null,
    ]);

    $factor->save();

    session()->put(PendingSecondFactor::IDENTITY_KEY, (int) $identity->id);
    session()->put(PendingSecondFactor::SINCE_KEY, now()->getTimestamp());
    session()->put(PendingSecondFactor::SECOND_FACTOR_KEY, now()->getTimestamp());
    session()->put(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY, 'totp');
    session()->put(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY, (int) $identity->id);

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/sign-in');

    expect($identity->account_type)->toBe(AccountType::ThirdParty)
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('is reachable only through the published contract', function (): void {
    // The implementation is a core internal; what an application names is this.
    expect($this->app->make(CompletesSignIn::class))->toBeInstanceOf(CompletesSignIn::class);
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Identity\VerifyTotp;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Enrolling a time-based second factor, over real requests (Phase 2
 * deliverable 5, decision 0020, task T12).
 *
 * What this file proves: an accepted password lands on the enrolment screen, the
 * screen shows a secret and a provisioning URI and never an address, a reload
 * shows the same secret, a correct code confirms the enrolment, the stored secret
 * is ciphertext, and a confirmed account cannot enrol again.
 *
 * The code costs are in TotpCostTest, replay is in TotpReplayTest, the audit
 * entries are in TotpAuditTest, who may reach these routes is in
 * TotpRouteAccessTest, and the pending window is in PendingWindowTest. From task
 * T14 this screen also takes a lock on the identity row and compares the
 * credential version before it creates anything, because showing the secret is a
 * write; EnrolmentRaceTest and CredentialVersionTest cover that, and every
 * assertion here is unchanged by it.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

it('sends an accepted password to the enrolment screen when nothing is enrolled', function (): void {
    $identity = $this->totpIdentity();

    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => 'correct horse battery',
    ])->assertRedirect('/sign-in/totp/enrol');

    // Still nobody signed in, and no factor row yet: the password screen does not
    // create one, the enrolment screen does.
    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and($this->totpFactor((int) $identity->id))->toBeNull();
});

it('shows a secret and a provisioning URI, and no address', function (): void {
    $identity = $this->totpPendingIdentity();

    $response = $this->get('http://ots.test/sign-in/totp/enrol');

    $secret = $this->totpSecret((int) $identity->id);

    $response->assertOk()
        // Grouped in fours on screen, which is how a person reads 32 characters
        // off a page without losing their place.
        ->assertSee(implode(' ', str_split($secret, 4)))
        ->assertSee('otpauth://totp/', escape: false)
        // Decision 0020 section 4: the label is identity:<id>, never an address.
        ->assertSee('identity%3A'.$identity->id, escape: false)
        ->assertDontSee('example.invalid')
        // It names no practice (decision 0015).
        ->assertDontSee('practice', escape: false);

    expect(strlen($secret))->toBe(32)
        ->and(strspn($secret, Totp::ALPHABET))->toBe(32);
});

it('sends Cache-Control no-store on every response that carries the secret', function (): void {
    $this->totpPendingIdentity();

    // A shared browser, a proxy or a back-button restore must not be able to
    // produce a credential that was shown once (decision 0020).
    //
    // Asserted as "contains", not as the whole value: Symfony adds `private` to
    // the directive list on a response that carries a session cookie, which every
    // response here does. `no-store` is the directive that matters and `private`
    // does not weaken it.
    $shown = $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    expect($shown->headers->get('Cache-Control'))->toContain('no-store');

    // The refused POST re-renders the same page with the same secret on it, so
    // it carries the header too.
    $refused = $this->post('http://ots.test/sign-in/totp/enrol', ['code' => '000000'])
        ->assertStatus(422);

    expect($refused->headers->get('Cache-Control'))->toContain('no-store');
});

it('creates one pending row, and shows the same secret on a reload', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $first = $this->totpSecret((int) $identity->id);

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    // A fresh secret per page view would silently break an authenticator the
    // person had already been given.
    expect($this->totpSecret((int) $identity->id))->toBe($first)
        ->and(TotpFactor::query()->where('identity_id', $identity->id)->count())->toBe(1)
        ->and($this->totpFactor((int) $identity->id)?->isConfirmed())->toBeFalse();
});

it('confirms enrolment with a correct code and marks the session', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])
        ->assertOk()
        ->assertSee('Second step complete');

    $factor = $this->totpFactor((int) $identity->id);

    expect($factor?->isConfirmed())->toBeTrue()
        ->and($factor?->last_step)->toBe($this->totpStep())
        // The second mark is written, and the first one survives: task T14 reads
        // both together.
        ->and(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe((int) $identity->id)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeInt()
        // And still nobody is signed in.
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('accepts a code typed with the spaces an app shows', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $code = $this->totpCode($this->totpSecret((int) $identity->id));

    $this->post('http://ots.test/sign-in/totp/enrol', [
        'code' => substr($code, 0, 3).' '.substr($code, 3),
    ])->assertOk()->assertSee('Second step complete');

    expect($this->totpFactor((int) $identity->id)?->isConfirmed())->toBeTrue();
});

it('refuses a wrong code and keeps the enrolment pending', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    // Two steps out: inside the alphabet, the right length, the right shape, and
    // not a code this factor will accept.
    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret, 2)])
        ->assertStatus(422)
        ->assertSee('That code is not correct');

    $factor = $this->totpFactor((int) $identity->id);

    expect($factor?->isConfirmed())->toBeFalse()
        ->and($factor?->last_step)->toBeNull()
        ->and($factor?->secret)->toBe($secret)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('stores the secret as ciphertext, with a null key reference', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    $raw = DB::connection(LandlordMigrations::CONNECTION)
        ->table(TotpFactor::TABLE)
        ->where('identity_id', $identity->id)
        ->first();

    // Decision 0020 section 1: no plain interim. A landlord dump must not yield a
    // working second factor.
    expect($raw?->secret)->not->toBe($secret)
        ->and($raw?->secret)->toBeString()
        ->and(json_encode($raw))->not->toContain($secret)
        // Null is the application encrypter's key until Phase 3 deliverable 1
        // (decision 0016). A non-null reference this version cannot resolve
        // fails closed in the cast.
        ->and($raw?->key_ref)->toBeNull();
});

it('keeps the secret out of every array and JSON form of the row', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $factor = $this->totpFactor((int) $identity->id);

    // One toArray() away from a log line or an exception context otherwise
    // (AGENTS.md rule 11).
    expect($factor?->toArray())->not->toHaveKey('secret')
        ->and(json_encode($factor))->not->toContain($this->totpSecret((int) $identity->id));
});

it('refuses to enrol an account that already holds a confirmed factor', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    // Re-enrolment is a credential change and is not a Phase 2 operation. The GET
    // says "not this screen" by sending the person to the code screen.
    $this->get('http://ots.test/sign-in/totp/enrol')->assertRedirect('/sign-in/totp');

    // And the POST does not re-confirm it, even with a correct code: the secret
    // is unchanged and the row keeps the step it already had.
    $before = $this->totpFactor((int) $identity->id);

    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret, 1)])
        ->assertRedirect('/sign-in/totp');

    $after = $this->totpFactor((int) $identity->id);

    expect($after?->secret)->toBe($secret)
        ->and($after?->last_step)->toBe($before?->last_step)
        ->and($after?->confirmed_at?->getTimestamp())->toBe($before?->confirmed_at?->getTimestamp());
});

it('is reachable through the published contract and not only through the screens', function (): void {
    // The contract is the one name an application may use (decision 0014).
    expect(app(VerifiesSecondFactor::class))->toBeInstanceOf(VerifyTotp::class);
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesPasskeys;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Registering a passkey, over real requests (Phase 2 deliverable 5, decision
 * 0021, task T13).
 *
 * What this file proves: the enrolment page issues a `create` challenge and shows
 * it as data, a correct response stores one credential and marks the session, the
 * stored label is ciphertext while the key is not, the cap is enforced, the
 * exclusion list is sent, and nobody is signed in.
 *
 * Assertions are in PasskeyVerificationTest, the counter in PasskeyCounterTest,
 * challenges in PasskeyChallengeTest, who may reach the routes in
 * PasskeyRouteAccessTest, the audit entries in PasskeyAuditTest, and the
 * cross-factor enrolment rule in SecondFactorEnrolmentTest.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

beforeEach(function (): void {
    $this->enablePasskeys();
});

it('issues a create challenge and puts the options in the page as data', function (): void {
    $this->totpIdentity();
    $this->passkeySignIn();

    $response = $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol');

    $response->assertOk()
        ->assertSee('Add a passkey')
        // Data, not executable script, so a later script-src 'self' policy needs
        // no exception for it.
        ->assertSee('<script type="application/json" id="ots-passkey-options">', escape: false)
        ->assertSee('"ceremony":"create"', escape: false)
        // The relying-party id is the canonical central host, from configuration.
        ->assertSee('"id":"'.self::PASSKEY_HOST.'"', escape: false)
        // Decision 0021 section 5 fixes these three.
        ->assertSee('"attestation":"none"', escape: false)
        ->assertSee('"userVerification":"preferred"', escape: false)
        ->assertSee('"residentKey":"discouraged"', escape: false)
        // Every sentence the browser half can render, and the button's second
        // label, are server constants on data attributes. The suite cannot run
        // JavaScript, so what is provable here is that the exact texts are in the
        // page and the script has none of its own to fall back on.
        ->assertSee('data-refusal="That passkey was not accepted. Try again."', escape: false)
        ->assertSee(
            'data-browser-failure="Your browser did not finish the passkey step. Check that the address bar '
            .'shows a secure connection, then try again."',
            escape: false,
        )
        ->assertSee('data-retry="Try again"', escape: false)
        // It names no practice, no account and no address.
        ->assertDontSee('example.invalid')
        ->assertDontSee('practice', escape: false);

    // strlen and not toHaveLength: the challenge is 32 random bytes, which is not
    // valid UTF-8, and a character-counting assertion would read fewer.
    expect(strlen($this->passkeyChallenge()))->toBe(32)
        ->and($this->passkeyChallengePurpose())->toBe(VerifyPasskey::PURPOSE_CREATE);
});

it('stores one credential for a correct response and marks the session', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $authenticator = PasskeyAuthenticator::create();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Reception key',
        'response' => $authenticator->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk()->assertJson(['ok' => true, 'redirect' => '/sign-in/second-factor']);

    $stored = $this->passkeys((int) $identity->id);

    expect($stored)->toHaveCount(1)
        ->and($stored[0]->credential_id)->toBe($authenticator->credentialId)
        ->and($stored[0]->public_key)->toBe($authenticator->coseKey())
        ->and($stored[0]->label)->toBe('Reception key')
        ->and($stored[0]->sign_count)->toBe(0)
        ->and($stored[0]->transports)->toBe('internal')
        ->and($stored[0]->last_used_at)->toBeNull()
        // The pass is recorded, with its method and its identity.
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeInt()
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBe(VerifyPasskey::SECOND_FACTOR)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBe((int) $identity->id)
        // And still nobody is signed in: task T14 is the task that calls the
        // guard.
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('stores the label as ciphertext and the public key in the clear', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled(label: 'Max personal phone');

    $raw = DB::connection(LandlordMigrations::CONNECTION)
        ->table(PasskeyFactor::TABLE)
        ->where('identity_id', $identityId)
        ->first();

    // Decision 0021 section 4, and the unevenness is the point: a public key is
    // public by construction, a label is a sentence somebody typed.
    //
    // Asserted with str_contains over the raw row rather than through a chained
    // expectation, because the row holds binary columns and the point is one
    // plain question: does the plaintext label appear anywhere in it.
    expect(str_contains((string) json_encode($raw), 'Max personal phone'))->toBeFalse();
    expect($raw?->label)->not->toBe('Max personal phone');
    expect($raw?->public_key)->toBe($authenticator->coseKey());
    // Null is the application encrypter's key until Phase 3 deliverable 1.
    expect($raw?->key_ref)->toBeNull();
});

it('keeps the label out of every array and JSON form of the row', function (): void {
    [$identityId] = $this->passkeyEnrolled(label: 'Clinic key');

    $factor = $this->passkeys($identityId)[0];

    // One toArray() away from a log line or an exception context otherwise
    // (AGENTS.md rule 11). The key is deliberately not hidden.
    expect(array_key_exists('label', $factor->toArray()))->toBeFalse();
    expect(array_key_exists('public_key', $factor->toArray()))->toBeTrue();
    expect(str_contains((string) json_encode($factor), 'Clinic key'))->toBeFalse();
});

it('refuses a label that is not a label, at the same answer as any other failure', function (mixed $label): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $authenticator = PasskeyAuthenticator::create();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => $label,
        'response' => $authenticator->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertStatus(422)->assertJson(['ok' => false]);

    expect($this->passkeys((int) $identity->id))->toBe([])
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
})->with([
    'empty' => [''],
    'whitespace only' => ['   '],
    'too long' => [str_repeat('a', 65)],
    'a control character' => ["key\x07here"],
    'a newline' => ["key\nhere"],
    'a nul byte' => ["key\0here"],
    'an array' => [['key']],
    'missing' => [null],
]);

it('accepts a 64-character label and refuses the 65th', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    // Measured with mb_strlen, so a non-Latin script gets the same allowance as
    // an English one: 64 characters, not 64 bytes.
    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => str_repeat('ключ', 16),
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    expect($this->passkeys((int) $identity->id))->toHaveCount(1);
});

it('refuses a response body over the size cap', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Oversized',
        'response' => str_repeat('a', VerifyPasskey::MAX_RESPONSE_BYTES + 1),
    ])->assertStatus(422);

    expect($this->passkeys((int) $identity->id))->toBe([]);
});

it('sends the existing credentials as the exclusion list', function (): void {
    [$identityId, $first] = $this->passkeyEnrolled();

    // So an authenticator that already holds a credential for this account
    // refuses to make a second rather than silently shadowing the first
    // (decision 0021 section 5).
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')
        ->assertOk()
        ->assertSee(PasskeyAuthenticator::base64url($first->credentialId), escape: false);

    expect($this->passkeys($identityId))->toHaveCount(1);
});

it('refuses the eleventh passkey', function (): void {
    [$identityId] = $this->passkeyEnrolled();

    // Nine more by hand, which is what the cap is measured against. Writing them
    // through the service would be nine ceremonies for one assertion about a
    // number.
    for ($i = 2; $i <= PasskeyFactor::MAXIMUM_PER_IDENTITY; $i++) {
        $extra = new PasskeyFactor;

        $extra->forceFill([
            'identity_id' => $identityId,
            'key_ref' => null,
            'label' => 'Spare '.$i,
            'credential_id' => random_bytes(32),
            'public_key' => random_bytes(77),
            'sign_count' => 0,
            'transports' => null,
        ]);

        $extra->save();
    }

    expect($this->passkeys($identityId))->toHaveCount(PasskeyFactor::MAXIMUM_PER_IDENTITY)
        // The ceiling exists because enrolment is reachable from a session that
        // is unthrottled until task T18.
        ->and(app(VerifiesPasskeys::class)->enrolmentOptions())->toBeNull();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertRedirect('/sign-in/passkey');
});

it('is reachable through the published contract and not only through the screens', function (): void {
    // The contract is the one name an application may use (decision 0014).
    expect(app(VerifiesPasskeys::class))->toBeInstanceOf(VerifyPasskey::class);
});

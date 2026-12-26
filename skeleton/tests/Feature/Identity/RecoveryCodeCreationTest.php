<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\RecoveryCodes;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Creating a set of recovery codes (Phase 2 deliverable 5, decision 0023
 * sections 1 and 3, task T14).
 *
 * What this file proves: ten codes, of the shape decision 0023 fixes, written by
 * **one explicit POST** and by nothing else — not by a GET, and not inside any of
 * the four factor responses tasks T12 and T13 shipped, which are unchanged.
 *
 * The codes are read out of the response because that one response is the only
 * place they exist: nothing stores them in the clear and no route shows them
 * again.
 *
 * Audit assertions count after $this->landlordAuditBaseline.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class, RecoveryFixtures::class);

it('creates ten codes of the right shape, shown in groups of four', function (): void {
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    expect($codes)->toHaveCount(RecoveryCode::SET_SIZE)
        ->and(array_unique($codes))->toHaveCount(RecoveryCode::SET_SIZE);

    foreach ($codes as $code) {
        // Six groups of four, as shown; 24 characters of the Base32 alphabet,
        // once the grouping is stripped.
        expect($code)->toMatch('/^[A-Z2-7]{4}(?: [A-Z2-7]{4}){5}$/');

        $raw = str_replace(' ', '', $code);

        expect(strlen($raw))->toBe(RecoveryCode::LENGTH)
            ->and(strspn($raw, RecoveryCode::ALPHABET))->toBe(RecoveryCode::LENGTH);
    }

    expect($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE);
});

it('stores a plain selector and a hash that is not the code', function (): void {
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    $rows = $this->recoveryCodeRows((int) $identity->id);

    expect($rows)->toHaveCount(RecoveryCode::SET_SIZE);

    $selectors = array_map(
        static fn (object $row): string => is_string($row->selector) ? $row->selector : '',
        $rows,
    );

    foreach ($codes as $code) {
        $raw = str_replace(' ', '', $code);
        $selector = substr($raw, 0, RecoveryCode::SELECTOR_LENGTH);
        $verifier = substr($raw, RecoveryCode::SELECTOR_LENGTH);

        expect($selectors)->toContain($selector);

        $row = collect($rows)->firstWhere('selector', $selector);

        expect($row)->not->toBeNull()
            // A hash the hasher recognises, and not the code: neither half of the
            // code appears in the stored value.
            ->and(Hash::info((string) $row->code_hash)['algo'])->not->toBeNull()
            ->and((string) $row->code_hash)->not->toContain($verifier)
            ->and((string) $row->code_hash)->not->toContain($raw)
            ->and(Hash::check($verifier, (string) $row->code_hash))->toBeTrue()
            ->and($row->used_at)->toBeNull();
    }
});

it('sends no-store on the one response that carries them', function (): void {
    $this->totpEnrolled();

    $response = $this->post('http://ots.test/sign-in/recovery-codes');

    $response->assertOk();

    // `toContain` rather than an exact match, for the reason `TotpEnrolmentTest`
    // gives: Laravel adds `private` of its own, and `no-store` is the directive
    // that matters.
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('has no GET that shows them, and no GET that mints them', function (): void {
    $this->totpEnrolled();

    $this->recoveryCreate();

    // 405: the route exists as a POST only. A GET that minted credentials could
    // be triggered from an <img> tag on any page on the internet, and a GET that
    // reissued them on reload would hand a fresh set to a back button.
    $this->get('http://ots.test/sign-in/recovery-codes')->assertStatus(405);
});

it('replaces the set rather than adding to it', function (): void {
    [$identity] = $this->totpEnrolled();

    $first = $this->recoveryCreate();

    $second = $this->recoveryCreate();

    expect($second)->toHaveCount(RecoveryCode::SET_SIZE)
        ->and(array_intersect($first, $second))->toBe([])
        // Ten rows, not twenty: the old set is deleted inside the same
        // transaction that writes the new one.
        ->and($this->recoveryCodeRows((int) $identity->id))->toHaveCount(RecoveryCode::SET_SIZE)
        ->and($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE);

    // And the first set no longer works.
    $this->post('http://ots.test/sign-in/recovery', ['code' => $first[0]])->assertStatus(422);
});

it('refuses a session that has only proved the password', function (): void {
    // Decision 0023 section 3: a password holder may not mint a recovery
    // credential. This session has a verified password and no pass.
    $identity = $this->totpPendingIdentity();

    $this->post('http://ots.test/sign-in/recovery-codes')->assertRedirect('/sign-in/second-factor');

    expect($this->recoveryCodeRows((int) $identity->id))->toBe([]);
});

it('is not created by any factor response', function (): void {
    // The four responses tasks T12 and T13 shipped are unchanged (decision 0023
    // section 3): a person is never shown ten codes in passing, in a response
    // whose job was something else.
    $this->enablePasskeys();

    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    // The authenticator enrolment screen and its POST.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    $enrolled = $this->post(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol', ['code' => $this->totpCode($secret)]);

    $enrolled->assertOk();

    expect($this->recoveryCodesIn($enrolled))->toBe([])
        ->and($this->recoveryCodeRows((int) $identity->id))->toBe([]);

    // The passkey enrolment screen and its POST, from the same session, which may
    // enrol because it has passed a factor.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $stored = $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'A key',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ]);

    $stored->assertOk();

    expect($this->recoveryCodesIn($stored))->toBe([])
        ->and($this->recoveryCodeRows((int) $identity->id))->toBe([]);

    // The code screen's POST, on a fresh sign-in.
    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->travel(60)->seconds();

    $verified = $this->post(self::PASSKEY_ORIGIN.'/sign-in/totp', ['code' => $this->totpCode($secret)]);

    $verified->assertOk();

    expect($this->recoveryCodesIn($verified))->toBe([])
        ->and($this->recoveryCodeRows((int) $identity->id))->toBe([]);
});

it('audits one creation, under the system actor, with no code in any column', function (): void {
    [$identity] = $this->totpEnrolled();

    $baseline = (int) AuditEntry::query()->max('id');

    $codes = $this->recoveryCreate();

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->action)->toBe(RecoveryCodes::AUDIT_ACTION_CREATED)
        ->and($entry->subject_type)->toBe(RecoveryCodes::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->id)
        // An identity belongs to the platform and not to a practice.
        ->and($entry->tenant_id)->toBeNull()
        // Written from a pending session, so the account is not the actor
        // (decision 0022 section 3). "Not a user actor" is the exact claim: the
        // suite runs in console, so `cli` is stored where a request stores
        // `system`.
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->context)->toBe(['count' => RecoveryCode::SET_SIZE]);

    // No code, no selector and no address in any column, read back through the
    // casts.
    foreach ($entry->getAttributes() as $value) {
        $stored = is_string($value) ? $value : '';

        expect($stored)->not->toContain('@example.invalid');

        foreach ($codes as $code) {
            expect($stored)->not->toContain(str_replace(' ', '', $code))
                ->and($stored)->not->toContain($this->selectorOf($code));
        }
    }
});

it('keeps the pass and leaves nobody signed in', function (): void {
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    // Creating codes is not a sign-in and does not consume the pass: the person
    // still has to choose Continue.
    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe((int) $identity->id)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBe('totp');
});

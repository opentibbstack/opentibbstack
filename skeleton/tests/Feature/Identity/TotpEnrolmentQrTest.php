<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Identity\EnrolmentQrCode;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The QR image on the authenticator setup page, over real requests (Phase 2
 * deliverable 5, decision 0020 section 2, task T12a).
 *
 * What this file proves: the setup page carries an inline SVG on the first load
 * and after a refused code, the setup key and the URI are still on it, the
 * response still sends `Cache-Control: no-store`, the page asks no other address
 * for anything, an image that cannot be made leaves a working page with neither
 * the secret nor the URI in the log, and no other page in the sign-in flow
 * carries the image at all.
 *
 * The path data itself — that it draws the encoder's matrix module for module —
 * is proved in `packages/core/tests/Unit/EnrolmentQrCodeTest.php`.
 *
 * **Pest cannot scan the image.** No test in this suite points a camera at a
 * screen; what is asserted is the markup and the data behind it. That a phone
 * reads the picture and enrols the right account is checked by Max, by hand,
 * with a phone and a real authenticator app.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is
 * what RollsBackLandlordRows needs.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

/**
 * The label the image is announced with, which is the one string that says "an
 * image is on this page".
 */
$label = 'QR code for your authenticator app';

/**
 * Every absolute http(s) address in a page.
 *
 * @return list<string>
 */
$addresses = static function (string $html): array {
    preg_match_all('#https?://[^"\'\s<>]+#', $html, $matches);

    return array_values(array_unique($matches[0]));
};

/**
 * The path data of the one `<path>` on a page, or an empty string.
 */
$pathData = static function (string $html): string {
    preg_match('/<path d="([0-9 \-Mhvz]+)"/', $html, $matches);

    return $matches[1] ?? '';
};

/**
 * Make the next provisioning URI one no QR symbol can hold.
 *
 * The honest way to make the encoder fail: the issuer is `app.name`, it appears
 * twice in the URI, and 2,953 bytes is the most a QR symbol carries at any
 * version and any error correction level. Nothing is mocked and no class in core
 * is replaced — the real class is asked to encode something real that does not
 * fit, which is also the shape a misconfigured `APP_NAME` would take in
 * production.
 */
$oversizeIssuer = static function (): void {
    config(['app.name' => str_repeat('A', 4000)]);
};

it('shows the image, the key and the link on the first load', function () use ($label): void {
    $identity = $this->totpPendingIdentity();

    $response = $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    $response
        ->assertSee($label)
        ->assertSee('<svg class="qr"', escape: false)
        ->assertSee('role="img"', escape: false)
        // Black modules on a white ground, written on the elements, so the code
        // does not invert with the browser's colour scheme. An inverted QR code
        // does not scan.
        ->assertSee('fill="#ffffff"', escape: false)
        ->assertSee('fill="#000000"', escape: false)
        ->assertSee('Scan this code with your authenticator app')
        // The fallback is still the whole of what was there before this task.
        ->assertSee('Cannot scan it?')
        ->assertSee(implode(' ', str_split($secret, 4)))
        ->assertSee('otpauth://totp/', escape: false)
        ->assertSee('identity%3A'.$identity->id, escape: false)
        ->assertSee('This setup key is shown once');

    // Still a credential (decision 0020): the image is the provisioning URI, so
    // it is the secret.
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('draws the image with escaped output and asks no other address for anything', function () use ($addresses): void {
    $this->totpPendingIdentity();

    $html = (string) $this->get('http://ots.test/sign-in/totp/enrol')->assertOk()->getContent();

    expect($html)->toMatch('/<path d="[0-9 \-Mhvz]+" fill="#000000">/')
        // No script, no data URI, no image file, no stylesheet or font from
        // anywhere (AGENTS.md rule 31).
        ->and($html)->not->toContain('<script')
        ->and($html)->not->toContain('data:')
        ->and($html)->not->toContain('src=')
        ->and($html)->not->toContain('<link')
        ->and($html)->not->toContain('@import')
        ->and($html)->not->toContain('url(');

    // The only absolute addresses on the page are the central host itself and
    // the SVG namespace, which is an identifier and not a request: nothing
    // fetches it, and the page renders with no network at all.
    foreach ($addresses($html) as $address) {
        expect($address === 'http://www.w3.org/2000/svg' || str_starts_with($address, 'http://ots.test'))
            ->toBeTrue("Unexpected address on the setup page: [{$address}].");
    }
});

it('shows the same image after a refused code, because the secret is the same', function () use ($label, $pathData): void {
    $identity = $this->totpPendingIdentity();

    $first = (string) $this->get('http://ots.test/sign-in/totp/enrol')->assertOk()->getContent();

    $secret = $this->totpSecret((int) $identity->id);

    $refused = $this->post('http://ots.test/sign-in/totp/enrol', ['code' => '000000'])
        ->assertStatus(422);

    $refused
        ->assertSee($label)
        ->assertSee('That code is not correct')
        ->assertSee(implode(' ', str_split($secret, 4)))
        ->assertSee('otpauth://totp/', escape: false);

    expect($refused->headers->get('Cache-Control'))->toContain('no-store');

    // The same secret draws the same picture, so somebody who mistyped a digit
    // does not have to add the account to their app again.
    expect($pathData((string) $refused->getContent()))
        ->toBe($pathData($first))
        ->not->toBe('');
});

it('leaves a working page when the image cannot be made', function () use ($label, $oversizeIssuer): void {
    $identity = $this->totpPendingIdentity();

    $oversizeIssuer();

    $response = $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    $response
        ->assertDontSee($label)
        ->assertDontSee('<svg', escape: false)
        ->assertDontSee('Cannot scan it?')
        // Exactly the page task T12 shipped, which every authenticator app can
        // still be set up from.
        ->assertSee('Add this account to an authenticator app')
        ->assertSee('Setup key')
        ->assertSee(implode(' ', str_split($secret, 4)))
        ->assertSee('otpauth://totp/', escape: false);

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    // And it is still an enrolment that can be finished.
    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])
        ->assertOk()
        ->assertSee('Second step complete');
});

it('reports the exception class and never the exception, the URI or the secret', function () use ($oversizeIssuer): void {
    $identity = $this->totpPendingIdentity();

    $oversizeIssuer();

    Exceptions::fake();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    Exceptions::assertReported(static function (RuntimeException $reported) use ($secret): bool {
        return str_contains($reported->getMessage(), 'WriterException')
            && ! str_contains($reported->getMessage(), $secret)
            && ! str_contains($reported->getMessage(), 'otpauth')
            // Not chained either: a previous exception would carry the message
            // this one exists to leave out.
            && $reported->getPrevious() === null;
    });
});

it('keeps the secret and the URI out of the log when the image cannot be made', function () use ($oversizeIssuer): void {
    $identity = $this->totpPendingIdentity();

    // The first load is what creates the factor row, so the secret has to be
    // read after it: the reload below is the one that cannot draw.
    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    expect($secret)->not->toBe('');

    $oversizeIssuer();

    /** @var list<string> $written */
    $written = [];

    Log::listen(function (MessageLogged $logged) use (&$written): void {
        $context = [];

        foreach ($logged->context as $key => $value) {
            // The context carries the exception object, which is where a
            // message, a trace and anything the trace quotes would arrive.
            $context[] = (string) $key.'='.($value instanceof Throwable
                ? $value::class.' '.$value->getMessage()
                : (is_scalar($value) ? (string) $value : gettype($value)));
        }

        $written[] = $logged->message.' '.implode(' ', $context);
    });

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    foreach ($written as $line) {
        expect($line)->not->toContain($secret)
            ->and($line)->not->toContain('otpauth')
            // The label is an id and never an address (decision 0020 section 4),
            // and not even the id belongs in a line about a drawing failure.
            ->and($line)->not->toContain('identity:'.$identity->id);
    }
});

it('never puts the image on the code page, the sign-in screens or the account page', function () use ($label): void {
    [, $secret] = $this->totpEnrolled();

    // The code screen: nothing to scan, because nothing is being enrolled.
    $this->get('http://ots.test/sign-in/totp')
        ->assertDontSee($label)
        ->assertDontSee('<svg', escape: false);

    // The account page of a completed sign-in (task T14).
    $this->post('http://ots.test/sign-in/recovery-codes');
    $this->post('http://ots.test/sign-in/continue');

    $this->get('http://ots.test/account')
        ->assertOk()
        ->assertDontSee($label)
        ->assertDontSee('<svg', escape: false);

    $this->post('http://ots.test/sign-out');

    // The sign-in screen, fresh and re-shown after a refused password.
    $this->get('http://ots.test/sign-in')
        ->assertDontSee($label)
        ->assertDontSee('<svg', escape: false);

    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => 'not the password',
    ])->assertDontSee($label)->assertDontSee('<svg', escape: false);

    // The probe: the secret the enrolment really used, so this test is standing
    // on an enrolment that happened rather than on four empty pages.
    expect($secret)->not->toBe('');
});

it('answers an absence rather than throwing, which is what the page relies on', function (): void {
    // A convenience must never be able to take the enrolment screen down. The
    // boundary that keeps this the only class drawing one is pinned by
    // tests/Architecture/QrLibraryBoundaryTest.php.
    Exceptions::fake();

    expect(app(EnrolmentQrCode::class)->forUri(str_repeat('A', 4000)))->toBeNull();

    Exceptions::assertReported(static fn (RuntimeException $reported): bool => str_contains(
        $reported->getMessage(),
        'could not be built',
    ));
});

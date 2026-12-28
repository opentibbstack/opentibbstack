<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\SessionEnded;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The page a browser lands on when its session has ended (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 4, task T17).
 *
 * One static page, declared `ots.central:guest`, holding one sentence and a link
 * onward. It exists because a sentence cannot be flashed across hosts and
 * because neither `/account` nor `/sign-in` is right for both cases.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

it('answers a browser with no session at all', function (): void {
    // Which is exactly what a browser arriving here has: the gate ended the
    // session before it redirected.
    $this->get('http://ots.test/session-ended')
        ->assertOk()
        ->assertSee(SessionEnded::MESSAGE)
        ->assertSee('Continue');
});

it('holds the sentence core sends to a JSON client', function (): void {
    // The application layer may not name a core internal (decision 0014 section
    // 4), so the Blade writes the sentence out and this is what keeps the two in
    // step. If the page stops containing it, the wording has drifted by client.
    $this->get('http://ots.test/session-ended')->assertSee(SessionEnded::MESSAGE);

    expect(SessionEnded::MESSAGE)->toBe('Your session has ended. Please sign in again.')
        ->and(SessionEnded::ROUTE)->toBe('ots.session-ended');
});

it('names no cause, no practice and no account', function (): void {
    $body = (string) $this->get('http://ots.test/session-ended')->getContent();

    foreach (['idle', 'absolute', 'credential', 'unstamped', 'alpha', 'identity:'] as $forbidden) {
        expect($body)->not->toContain($forbidden);
    }
});

it('links onward with a relative URL, so it stays on this central host', function (): void {
    // Every central host serves these pages. An absolute link would move the
    // browser to the canonical one, where its session cookie does not go.
    $body = (string) $this->get('http://ots.test/session-ended')->getContent();

    expect($body)->toContain('href="/account"')
        ->and($body)->not->toContain('href="http://ots.test/account"');
});

it('is the neutral page on a practice host, like every other central path', function (): void {
    $this->handoffPractice('alpha');

    $this->get('http://alpha.ots.test/session-ended')
        ->assertNotFound()
        ->assertSee('This address does not exist', escape: false);
});

it('is reachable while signed in, and does not end that session', function (): void {
    // Somebody may land here from one tab while another is still working. The
    // page decides nothing: the gate has already acted, and this is only what it
    // says.
    $this->totpSignedIn();

    $this->get('http://ots.test/session-ended')->assertOk();

    expect($this->app->make('auth')->guard()->check())->toBeTrue();
});

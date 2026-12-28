<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\RequireRecentFactor;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The confirmation page says what the middleware says (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 13, task T17 PR B).
 *
 * The sentence lives twice: once in `RequireRecentFactor::MESSAGE`, which answers
 * a request that expects JSON, and once written out in
 * `auth/re-authenticate.blade.php`. The obvious thing would be to render the
 * constant, but the application layer may not name a core internal (decision 0014
 * section 4, enforced by Deptrac) and the sentence is not on a published
 * contract. So this file is what keeps the two in step — exactly as
 * `SessionEndedPageTest` does for `SessionEnded::MESSAGE`.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class);

it('renders the sentence the middleware answers with', function (): void {
    $this->totpSignedIn();

    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        ->assertSee(RequireRecentFactor::MESSAGE)
        ->assertSee('Please confirm it is you before you continue.');
});

it('keeps the page out of search engines and out of caches', function (): void {
    $this->totpSignedIn();

    $response = $this->get(self::HOST.'/re-authenticate')->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->getContent())->toContain('noindex, nofollow');
});

it('keeps its title and its heading', function (): void {
    // The title is a name somebody reads in a browser tab while they look for the
    // right window, so it is pinned rather than left to drift from the heading.
    $this->totpSignedIn();

    $content = (string) $this->get(self::HOST.'/re-authenticate')->getContent();

    expect($content)->toContain('<title>Confirm it is you</title>')
        ->and($content)->toContain('<h1>Confirm it is you</h1>');
});

it('offers a way out that needs no confirmation', function (): void {
    // Two of them, and both deliberate: Cancel, which goes back to the account
    // page, and Sign out, which decision 0026 section 11 keeps from behind a
    // recent factor because somebody who believes a stranger holds their account
    // must be able to press it at once.
    $this->totpSignedIn();

    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        ->assertSee('>Cancel</a>', escape: false)
        ->assertSee(route('ots.sign-out'), escape: false);
});

it('links onward with a relative URL', function (): void {
    // So the page stays on the central host the request arrived on: every central
    // host serves these pages, and an absolute URL would move the browser to the
    // canonical one, where its session cookie does not go.
    $this->totpSignedIn();

    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        ->assertSee('href="/account"', escape: false);
});

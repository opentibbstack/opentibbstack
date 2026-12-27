<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Identity\HandoffCode;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The four screens of the handoff, over the real routes (Phase 2 deliverable 3,
 * decision 0024, task T10 PR B).
 *
 * PR A proved the mechanism through `Contracts\HandsOffToTenant` and registered
 * no route. This file is the other half: the six routes PR B registers, driven as
 * a browser drives them — a POST on a central host, a redirect to the practice, a
 * redirect back, a form, a cross-host POST, and a page.
 *
 * ## What the runner cannot show
 *
 *  - **No test here can see a 419.** `PreventRequestForgery::handle()` returns
 *    early on `runningUnitTests()`, so the CSRF check never fires under Pest at
 *    all — with a token, without one or with a wrong one. That the exchange path
 *    is exempt and the declarations are ordered ahead of the check is read from
 *    the configuration by `tests/Architecture/CsrfExemptionTest.php` and
 *    `tests/Architecture/MiddlewareOrderTest.php`, which is the division
 *    `CentralHostSignInTest` has used since task T9.
 *  - **Pest cannot run `public/js/handoff.js`.** There is no browser here, so
 *    nothing submits the issue form on its own. What is asserted is the form the
 *    script would submit and the always-visible **Continue** button that submits
 *    the same form when the script is blocked, missing or broken — which is why
 *    the button is not inside a `<noscript>` block.
 *  - **One session bag, not two.** Laravel's session store is one in-memory
 *    attribute bag for the whole test, so the central and practice sessions a
 *    browser keeps apart are one here. What that cannot express — a token bound
 *    to one browser presented from another — is PR A's
 *    `HandoffExchangeOrderTest`, through the fixtures. What it can express, and
 *    this file does, is the order of the legs over the real routes.
 *  - **Every origin core builds is `https`** (`Tenancy\TenantHost`), while the
 *    suite drives plain `http`. So the assertions below are on the `https`
 *    origins in the `Location` headers and in the form action, and the next
 *    request is made against the same host over `http`. That is the shape the
 *    deployment has: the handoff cannot be clicked through over plain http at
 *    all.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

/**
 * One query value out of a response's `Location`.
 */
function t10bQuery(TestResponse $response, string $key): ?string
{
    $location = $response->headers->get('Location');

    if (! is_string($location)) {
        return null;
    }

    $query = parse_url($location, PHP_URL_QUERY);

    if (! is_string($query)) {
        return null;
    }

    parse_str($query, $values);

    $value = $values[$key] ?? null;

    return is_string($value) ? $value : null;
}

/**
 * The token out of the issue page, read from the hidden field.
 */
function t10bToken(TestResponse $response): ?string
{
    $matched = preg_match(
        '/name="'.preg_quote(HandoffController::TOKEN_FIELD, '/').'" value="([0-9a-f]{60})"/',
        $response->getContent() === false ? '' : $response->getContent(),
        $matches,
    );

    return $matched === 1 ? $matches[1] : null;
}

it('walks all four legs over the real routes', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    // Leg 1, on the central host: a POST naming the membership row.
    $start = $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membership->getKey()]);

    $start->assertStatus(303)
        ->assertRedirect('https://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');

    // Leg 2, on the practice host: the handle is minted and the browser is sent
    // back to the central host it came from.
    $arrive = $this->get('http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');

    $arrive->assertStatus(303);

    $handle = t10bQuery($arrive, HandoffController::HANDLE_PARAM);

    expect($handle)->not->toBeNull()
        ->and(HandoffCode::isHandle((string) $handle))->toBeTrue()
        ->and($arrive->headers->get('Location'))
        ->toStartWith('https://ots.test/handoff/issue?');

    // Leg 3, back on the central host: the token, in one page that posts it on.
    $issue = $this->get('http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.$handle);

    $issue->assertOk()
        ->assertSee('action="https://alpha.ots.test/practice/enter"', false)
        ->assertSee('Continue');

    $token = t10bToken($issue);

    expect($token)->not->toBeNull();

    // Leg 4, on the practice host: the token is spent and the person is in.
    $enter = $this->post('http://alpha.ots.test/practice/enter', [
        HandoffController::TOKEN_FIELD => $token,
    ]);

    $enter->assertStatus(303)->assertRedirect('http://alpha.ots.test/practice');

    $this->get('http://alpha.ots.test/practice')
        ->assertOk()
        ->assertSee('Inside this practice');
});

it('serves the issue page with a form the script and a person can both submit', function (): void {
    // Pest cannot run handoff.js, so what is proved is what the script acts on:
    // one form with the id the script looks for, the token in a hidden field, and
    // an ordinary submit button that finishes the handoff when the script does
    // not. The button is deliberately not inside <noscript>, which answers only
    // the case where scripting is switched off.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membership->getKey()]);

    $arrive = $this->get('http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');

    $issue = $this->get(
        'http://ots.test/handoff/issue?'
        .HandoffController::HANDLE_PARAM.'='.t10bQuery($arrive, HandoffController::HANDLE_PARAM)
    );

    $issue->assertOk()
        ->assertSee('id="ots-handoff"', false)
        ->assertSee('<button type="submit">Continue</button>', false)
        ->assertSee('src="/js/handoff.js"', false)
        // No inline script and no Vite: the submit is the static file above.
        ->assertDontSee('<script>', false)
        ->assertDontSee('@vite', false)
        ->assertDontSee('<noscript', false);
});

it('carries the token in exactly one response body, and in no URL and no header', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $start = $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membership->getKey()]);
    $arrive = $this->get('http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');
    $issue = $this->get(
        'http://ots.test/handoff/issue?'
        .HandoffController::HANDLE_PARAM.'='.t10bQuery($arrive, HandoffController::HANDLE_PARAM)
    );

    $token = (string) t10bToken($issue);

    $enter = $this->post('http://alpha.ots.test/practice/enter', [HandoffController::TOKEN_FIELD => $token]);
    $landing = $this->get('http://alpha.ots.test/practice');

    $bodies = 0;

    foreach ([$start, $arrive, $issue, $enter, $landing] as $response) {
        $body = $response->getContent();

        if (is_string($body) && str_contains($body, $token)) {
            $bodies++;
        }

        // No header, which includes every Location: a token in a URL is a token
        // in an access log, in a Referer and in browser history (decision 0024
        // section 4).
        foreach ($response->headers->all() as $values) {
            foreach ($values as $value) {
                expect((string) $value)->not->toContain($token);
            }
        }
    }

    // The issue page, and nothing else. "The token appears in exactly one
    // response and is never rendered again."
    expect($bodies)->toBe(1);
});

it('sends no-referrer on every leg, and no-store on the one page carrying a token', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $start = $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membership->getKey()]);
    $arrive = $this->get('http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');
    $issue = $this->get(
        'http://ots.test/handoff/issue?'
        .HandoffController::HANDLE_PARAM.'='.t10bQuery($arrive, HandoffController::HANDLE_PARAM)
    );
    $enter = $this->post('http://alpha.ots.test/practice/enter', [
        HandoffController::TOKEN_FIELD => (string) t10bToken($issue),
    ]);

    // Legs 2 and 3 carry a handle in a query string; leg 4 carries a token in a
    // body. One rule for all four rather than four decisions.
    foreach ([$start, $arrive, $issue, $enter] as $response) {
        expect($response->headers->get('Referrer-Policy'))->toBe(HandoffController::NO_REFERRER);
    }

    // The one response in OTS that ever carries a handoff token (decision 0023
    // section 3's rule for any response carrying a credential).
    expect($issue->headers->get('Cache-Control'))->toContain(HandoffController::NO_STORE);
});

it('names no practice, no address and no token on any page of the flow but the picker', function (): void {
    // decision 0015 and AGENTS.md rule 11. The fixture's practice is named
    // "Practice alpha" and its subdomain is "alpha". Task T11 put the name on the
    // account page on purpose — it is the picker, and the one reader is the
    // account that holds the membership — so the account response is excluded
    // from the loop below and asserted on its own. Every other page of the flow
    // still names no practice.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $account = $this->get('http://ots.test/account');

    $start = $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membership->getKey()]);
    $arrive = $this->get('http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test');
    $issue = $this->get(
        'http://ots.test/handoff/issue?'
        .HandoffController::HANDLE_PARAM.'='.t10bQuery($arrive, HandoffController::HANDLE_PARAM)
    );
    $this->post('http://alpha.ots.test/practice/enter', [
        HandoffController::TOKEN_FIELD => (string) t10bToken($issue),
    ]);

    $landing = $this->get('http://alpha.ots.test/practice');

    foreach ([$start, $arrive, $issue, $landing] as $response) {
        $response->assertDontSee($tenant->name)
            ->assertDontSee('example.invalid');
    }

    // The picker, and only the picker: the name is there, the address is not.
    $account->assertSee($tenant->name)
        ->assertDontSee('example.invalid');

    // The practice page names no subdomain either, where the account page names
    // one on purpose.
    $landing->assertDontSee('alpha');
});

it('lists every membership by name and subdomain, in one order, with no state', function (): void {
    [$identity] = $this->totpSignedIn();

    $second = $this->handoffPractice('bravo');
    $first = $this->handoffPractice('alpha');
    // Suspended, and listed like any other: the page carries no practice state,
    // and choosing it answers the one refusal sentence.
    $halted = $this->handoffPractice('charlie', TenantState::Suspended);

    foreach ([$second, $first, $halted] as $tenant) {
        $this->handoffMembership($identity, $tenant);
    }

    $account = $this->get('http://ots.test/account');

    $body = $account->assertOk()->getContent();

    expect(is_string($body))->toBeTrue();

    $body = (string) $body;

    // Ordered, whatever order the rows were written in. The fixture names a
    // practice "Practice <subdomain>", so name order and subdomain order agree
    // here; `AccountPickerTest` is where they are made to disagree.
    expect(strpos($body, '>alpha<'))->toBeLessThan((int) strpos($body, '>bravo<'))
        ->and(strpos($body, '>bravo<'))->toBeLessThan((int) strpos($body, '>charlie<'));

    $account->assertSee('Choose a practice to work in')
        // Task T11: the name of every practice this account holds, including the
        // suspended one, which is listed like any other.
        ->assertSee($first->name)
        ->assertSee($second->name)
        ->assertSee($halted->name)
        // No state, in either direction.
        ->assertDontSee('suspended')
        ->assertDontSee('unavailable');
});

it('says one plain sentence to an account that is a member of nothing', function (): void {
    $this->totpSignedIn();

    $this->get('http://ots.test/account')
        ->assertOk()
        ->assertSee('not a member of any practice yet')
        ->assertDontSee('Choose a practice to work in');
});

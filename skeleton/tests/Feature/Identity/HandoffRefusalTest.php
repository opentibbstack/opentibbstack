<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use OpenTibbStack\Core\Enums\TenantState;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * One sentence, one status, one set of bytes, for every cause (Phase 2
 * deliverable 3, decision 0024 section 8, task T10 PR B).
 *
 * "A different sentence per cause is how a stranger learns which practices exist
 * and who belongs to them." PR A proved that every cause answers `null` across
 * the contract; this file proves that every cause answers the **same response**
 * across the two central legs, which is the half a person can actually see.
 *
 * The comparison is on the whole body and not on the sentence, because the
 * account page carries the membership list and a refusal that re-rendered a
 * different list would be a different answer. Every case below runs against one
 * session holding one set of memberships, so the only thing that could differ is
 * the refusal itself.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

it('answers every cause of a refused handoff with the same bytes and the same status', function (): void {
    [$mine] = $this->totpSignedIn('owner');
    $stranger = $this->totpIdentity('other');

    $alpha = $this->handoffPractice('alpha');
    $halted = $this->handoffPractice('halted', TenantState::Suspended);
    $gone = $this->handoffPractice('gone', TenantState::Exited);

    // Written first, all of them, so that the account page renders the same list
    // in every case below and the only difference left is the refusal.
    $this->handoffMembership($mine, $alpha);
    $suspended = $this->handoffMembership($mine, $halted);
    $exited = $this->handoffMembership($mine, $gone);
    $notMine = $this->handoffMembership($stranger, $alpha);

    $causes = [
        // A membership id no row holds.
        'no such membership' => fn () => $this->post('http://ots.test/handoff', [
            HandoffController::MEMBERSHIP_FIELD => 0,
        ]),
        // A membership that is somebody else's (AGENTS.md rule 17).
        'somebody else\'s membership' => fn () => $this->post('http://ots.test/handoff', [
            HandoffController::MEMBERSHIP_FIELD => $notMine->getKey(),
        ]),
        // A practice that does not serve requests. `suspended` and `exited` are
        // refused in the same words, with no indication which it was.
        'a suspended practice' => fn () => $this->post('http://ots.test/handoff', [
            HandoffController::MEMBERSHIP_FIELD => $suspended->getKey(),
        ]),
        'a practice that has left' => fn () => $this->post('http://ots.test/handoff', [
            HandoffController::MEMBERSHIP_FIELD => $exited->getKey(),
        ]),
        // Not a whole number, which is refused at the same cost as a row that
        // belongs to somebody else.
        'a membership id that is not a number' => fn () => $this->post('http://ots.test/handoff', [
            HandoffController::MEMBERSHIP_FIELD => ['1'],
        ]),
        // The issue leg: a handle that is not a handle, and a handle nothing
        // minted.
        'a handle that is not a handle' => fn () => $this->get(
            'http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'=not-a-handle'
        ),
        'no handle at all' => fn () => $this->get('http://ots.test/handoff/issue'),
        'a handle nothing minted' => fn () => $this->get(
            'http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.str_repeat('ab', 16)
        ),
    ];

    $answers = [];

    foreach ($causes as $name => $cause) {
        $response = $cause();

        $response->assertStatus(HandoffController::REFUSAL_STATUS)
            ->assertSee(HandoffController::REFUSAL);

        $answers[$name] = $response->getContent();
    }

    // Every cause, byte for byte.
    expect(array_unique(array_values($answers)))->toHaveCount(1);
});

it('says no state and no account in a refusal, and names which entry was refused nowhere', function (): void {
    [$identity] = $this->totpSignedIn();

    $halted = $this->handoffPractice('halted', TenantState::Suspended);

    $membership = $this->handoffMembership($identity, $halted);

    $refused = $this->post('http://ots.test/handoff', [
        HandoffController::MEMBERSHIP_FIELD => $membership->getKey(),
    ]);

    $refused->assertStatus(HandoffController::REFUSAL_STATUS)
        // The name and the subdomain are both on the page because the membership
        // is listed, which is the list the person was looking at (task T11);
        // nothing says which one was refused or why.
        ->assertSee($halted->name)
        ->assertDontSee('suspended')
        ->assertDontSee('exited')
        ->assertDontSee('example.invalid');

    // And it is not a response anything downstream may re-render, because the
    // list on it is personal data (task T11).
    expect($refused->headers->get('Cache-Control'))->toContain(HandoffController::NO_STORE);
});

it('keeps the chosen practice on a refused issue, and forgets it on a successful one', function (): void {
    // Decision 0024 section 8: a refused issue keeps the choice, so somebody
    // whose practice was briefly unreachable can press the button again rather
    // than starting over; a successful one forgets it, so a reload mints nothing.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('alpha');
    $membership = $this->handoffMembership($identity, $tenant);

    $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => $membership->getKey()])
        ->assertStatus(303);

    // A refused issue: no handle was minted, so there is nothing to bind to.
    $this->get('http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'=not-a-handle')
        ->assertStatus(HandoffController::REFUSAL_STATUS);

    // The choice survived it: the arrival leg and a real handle still work.
    $arrive = $this->get('http://alpha.ots.test/practice/enter');

    $location = (string) $arrive->headers->get('Location');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $handle = is_string($query[HandoffController::HANDLE_PARAM] ?? null)
        ? $query[HandoffController::HANDLE_PARAM]
        : '';

    $this->get('http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.$handle)->assertOk();

    // And a reload of the issue leg mints nothing, because the choice is gone.
    $this->get('http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'='.$handle)
        ->assertStatus(HandoffController::REFUSAL_STATUS);
});

<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\HandoffController;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;
use Tests\TestCase;

/*
 * The practice picker (Phase 2 deliverable 4, task T11).
 *
 * `/account` is the picker — task T11 registers no route of its own — and from
 * this task each entry carries the practice's **name**, with its subdomain as
 * secondary text beside it. Max decided that on 2026-12-27, to be recorded as
 * decision 0025. It supersedes the "named by subdomain and never by
 * `tenants.name`" half of one bullet in decision 0024 section 8 and nothing else
 * in that section; decision 0015's classification of the column is unchanged, and
 * the last two tests in this file are what hold that line — a name reaches no
 * `Location`, no log line and no audit entry anywhere in the handoff.
 *
 * ## No patient case here, because a patient cannot sign in yet
 *
 * The decision covers "every signed-in person, patients included", but
 * `AccountType::Patient` is refused at the sign-in screen today — Phase 2
 * deliverable 2, proven by `SignInAccountTypeTest` — so there is no signed-in
 * patient session to render this page for, and the sign-in rules are not this
 * task's to change. When Phase 9 gives patients a screen, the picker needs no
 * change to serve them: nothing below reads an account type.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

/**
 * The response body, as a string.
 */
function t11Body(string $url = 'http://ots.test/account'): string
{
    /** @var TestCase $test */
    $test = test();

    $body = $test->get($url)->assertOk()->getContent();

    return is_string($body) ? $body : '';
}

/**
 * Where a subdomain appears in a body, as the text of its own span.
 */
function t11At(string $body, string $subdomain): int
{
    $at = strpos($body, '>'.$subdomain.'<');

    return $at === false ? -1 : $at;
}

/**
 * One query value out of a response's `Location`.
 *
 * A copy of `HandoffPagesTest`'s, under this file's own name: Pest declares a
 * test file's `function` helpers globally for the whole suite, so two files
 * sharing a name is a fatal redeclaration and the convention here is a per-file
 * prefix (`HandoffPageRouteAccessTest` and `PracticeSignOutTest` both follow it).
 */
function t11Query(TestResponse $response, string $key): ?string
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
function t11Token(TestResponse $response): string
{
    $body = $response->getContent();

    $matched = preg_match(
        '/name="'.preg_quote(HandoffController::TOKEN_FIELD, '/').'" value="([0-9a-f]{60})"/',
        is_string($body) ? $body : '',
        $matches,
    );

    return $matched === 1 ? $matches[1] : '';
}

it('names every practice this account holds, with its subdomain beside it', function (): void {
    [$identity] = $this->totpSignedIn();

    $alpha = $this->handoffPractice('alpha', name: 'Alpha Family Practice');
    $bravo = $this->handoffPractice('bravo', name: 'Bravo Health Centre');

    foreach ([$alpha, $bravo] as $tenant) {
        $this->handoffMembership($identity, $tenant);
    }

    $this->get('http://ots.test/account')
        ->assertOk()
        ->assertSee('Choose a practice to work in')
        ->assertSee('Alpha Family Practice')
        ->assertSee('Bravo Health Centre')
        // Both inside the one button, so the accessible name of the control is
        // the practice and the subdomain rather than one of them.
        ->assertSee('<span class="practice-name">Alpha Family Practice</span>', false)
        ->assertSee('<span class="practice-subdomain">alpha</span>', false);
});

it('names no practice that belongs to somebody else', function (): void {
    // The list is this identity's own memberships and nothing wider. A practice
    // somebody else belongs to is not named, and neither is its subdomain — which
    // is the half that was already true before task T11 and stays true.
    [$mine] = $this->totpSignedIn('owner');
    $stranger = $this->totpIdentity('other');

    $mineTenant = $this->handoffPractice('mine', name: 'My Own Practice');
    $theirs = $this->handoffPractice('theirsub', name: 'Their Private Clinic');

    $this->handoffMembership($mine, $mineTenant);
    $this->handoffMembership($stranger, $theirs);

    $this->get('http://ots.test/account')
        ->assertOk()
        ->assertSee('My Own Practice')
        ->assertDontSee('Their Private Clinic')
        ->assertDontSee('theirsub');
});

it('orders by name without regard to case, then by subdomain', function (): void {
    // Sorted in PHP, never in SQL (decision 0015 forbids an `ORDER BY` on the
    // name outright). Two things are pinned here that a naive `strcmp` would get
    // wrong: a lower-case initial sorts with its upper-case one rather than after
    // every capital, and two practices sharing a name come out in one fixed order
    // instead of whichever the rows were read in.
    [$identity] = $this->totpSignedIn();

    // Written in an order that is neither the answer nor its reverse.
    $written = [
        $this->handoffPractice('mike', name: 'Same Name'),
        $this->handoffPractice('zulu', name: 'beta Clinic'),
        $this->handoffPractice('delta', name: 'Same Name'),
        $this->handoffPractice('yankee', name: 'Alpha Clinic'),
    ];

    foreach ($written as $tenant) {
        $this->handoffMembership($identity, $tenant);
    }

    $body = t11Body();

    // "Alpha Clinic", "beta Clinic", "Same Name" (delta), "Same Name" (mike).
    $order = ['yankee', 'zulu', 'delta', 'mike'];

    $positions = array_map(static fn (string $subdomain): int => t11At($body, $subdomain), $order);

    expect($positions)->not->toContain(-1)
        // Strictly increasing, which is the whole claim.
        ->and($positions[0])->toBeLessThan($positions[1])
        ->and($positions[1])->toBeLessThan($positions[2])
        ->and($positions[2])->toBeLessThan($positions[3]);
});

it('renders the same order on every view of the page', function (): void {
    // "The order is always the same." Two renders of the same memberships, with
    // nothing changed in between, are the same bytes.
    [$identity] = $this->totpSignedIn();

    foreach (['mike' => 'Same Name', 'delta' => 'Same Name', 'zulu' => 'beta Clinic'] as $subdomain => $name) {
        $this->handoffMembership($identity, $this->handoffPractice($subdomain, name: $name));
    }

    expect(t11Body())->toBe(t11Body());
});

it('escapes a practice name that contains markup', function (): void {
    // AGENTS.md rule 22. The name is a stored value an operator typed, rendered
    // through Blade's escaping output and through nothing else: there is no raw
    // output syntax anywhere on this page.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('markup', name: '<script>alert("x")</script> & \'co\'');

    $this->handoffMembership($identity, $tenant);

    $body = t11Body();

    expect($body)->toContain('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; &#039;co&#039;')
        ->and($body)->not->toContain('<script>')
        ->and($body)->not->toContain('alert("x")');
});

it('shows no practice state, whatever state the practice is in', function (): void {
    // A suspended practice and one that has left are listed like any other, and
    // nothing on the page says so. Choosing one answers the one refusal sentence,
    // which is what `HandoffRefusalTest` pins.
    [$identity] = $this->totpSignedIn();

    $active = $this->handoffPractice('active', name: 'Active Practice');
    $halted = $this->handoffPractice('halted', TenantState::Suspended, 'Halted Practice');
    $gone = $this->handoffPractice('gone', TenantState::Exited, 'Gone Practice');

    foreach ([$active, $halted, $gone] as $tenant) {
        $this->handoffMembership($identity, $tenant);
    }

    $this->get('http://ots.test/account')
        ->assertOk()
        ->assertSee('Active Practice')
        ->assertSee('Halted Practice')
        ->assertSee('Gone Practice')
        ->assertDontSee('suspended')
        ->assertDontSee('exited')
        ->assertDontSee('read-only')
        ->assertDontSee('unavailable')
        ->assertDontSee('available');
});

it('sends no-store on the picker and on both refusals', function (): void {
    // The page carries personal data now, so it is not a response a shared
    // browser or a back button may reproduce. One place sets it —
    // `AccountPage::accountResponse()` — so the page and the two refusals that
    // re-render it cannot drift apart.
    [$identity] = $this->totpSignedIn();

    $this->handoffMembership($identity, $this->handoffPractice('alpha'));

    $page = $this->get('http://ots.test/account');

    // Leg 1 refusing: a membership id no row holds.
    $start = $this->post('http://ots.test/handoff', [HandoffController::MEMBERSHIP_FIELD => 0]);

    // Leg 3 refusing: a handle that is not a handle.
    $issue = $this->get('http://ots.test/handoff/issue?'.HandoffController::HANDLE_PARAM.'=not-a-handle');

    $page->assertOk();
    $start->assertStatus(HandoffController::REFUSAL_STATUS);
    $issue->assertStatus(HandoffController::REFUSAL_STATUS);

    foreach ([$page, $start, $issue] as $response) {
        expect($response->headers->get('Cache-Control'))->toContain(HandoffController::NO_STORE);
    }
});

it('still renders the list for an account that belongs to exactly one practice', function (): void {
    // Deliberately not an automatic entry. "Leave this practice" returns to
    // `/account`, so entering the only membership automatically would send
    // somebody who had just left straight back in, with no way off the loop but
    // signing out centrally.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('only', name: 'The Only Practice');

    $this->handoffMembership($identity, $tenant);

    $this->get('http://ots.test/account')
        ->assertOk()
        ->assertHeaderMissing('Location')
        ->assertSee('Choose a practice to work in')
        ->assertSee('The Only Practice')
        ->assertSee('<span class="practice-subdomain">only</span>', false);
});

it('loads the practices in one query, whatever the number of memberships', function (): void {
    // "Eager loaded, never one query per row." Counted by what the statements
    // name rather than by a total, because a page view also reads the identity
    // behind the guard and that is not what is under test.
    [$identity] = $this->totpSignedIn();

    $count = function (): array {
        $memberships = 0;
        $practices = 0;

        DB::listen(static function (QueryExecuted $query) use (&$memberships, &$practices): void {
            if (str_contains($query->sql, 'identity_tenant')) {
                $memberships++;
            } elseif (str_contains($query->sql, '`tenants`')) {
                $practices++;
            }
        });

        $this->get('http://ots.test/account')->assertOk();

        return ['memberships' => $memberships, 'practices' => $practices];
    };

    foreach (['a', 'b'] as $subdomain) {
        $this->handoffMembership($identity, $this->handoffPractice($subdomain));
    }

    expect($count())->toBe(['memberships' => 1, 'practices' => 1]);

    foreach (['c', 'd', 'e', 'f', 'g', 'h'] as $subdomain) {
        $this->handoffMembership($identity, $this->handoffPractice($subdomain));
    }

    // Eight memberships, and the same two statements.
    expect($count())->toBe(['memberships' => 1, 'practices' => 1]);
});

it('puts a practice name in no Location header, no log line and no audit entry across the handoff', function (): void {
    // Decision 0015's rules for coders, unchanged by task T11: the name is on a
    // page and in none of the machine-readable trails. Driven over the real
    // routes, all four legs, with a name no other fixture uses so that a
    // substring match means something.
    [$identity] = $this->totpSignedIn();

    $name = 'Wintermute Endocrinology';

    $tenant = $this->handoffPractice('alpha', name: $name);
    $membership = $this->handoffMembership($identity, $tenant);

    $lines = [];

    Log::listen(static function (object $message) use (&$lines): void {
        /** @var object{message: string, context: array<string, mixed>} $message */
        $lines[] = $message->message.' '.json_encode($message->context);
    });

    $floor = (int) AuditEntry::query()->max('id');

    $account = $this->get('http://ots.test/account');

    $start = $this->post('http://ots.test/handoff', [
        HandoffController::MEMBERSHIP_FIELD => $membership->getKey(),
    ]);

    $arrive = $this->get(
        'http://alpha.ots.test/practice/enter?'.HandoffController::CENTRAL_PARAM.'=ots.test'
    );

    $issue = $this->get(
        'http://ots.test/handoff/issue?'
        .HandoffController::HANDLE_PARAM.'='.t11Query($arrive, HandoffController::HANDLE_PARAM)
    );

    $enter = $this->post('http://alpha.ots.test/practice/enter', [
        HandoffController::TOKEN_FIELD => t11Token($issue),
    ]);

    $landing = $this->get('http://alpha.ots.test/practice');

    $signOut = $this->post('http://alpha.ots.test/practice/sign-out');

    // The page is the one place the name belongs; the refusal re-renders it, and
    // nothing else in the flow carries it at all.
    $account->assertOk()->assertSee($name);

    foreach ([$account, $start, $arrive, $issue, $enter, $landing, $signOut] as $response) {
        foreach ($response->headers->all() as $header => $values) {
            foreach ($values as $value) {
                expect((string) $value)->not->toContain($name);
            }

            // Named explicitly, because a redirect is the one header that
            // carries a destination somebody could put a name in.
            if ($header === 'location') {
                expect((string) ($values[0] ?? ''))->not->toContain($name);
            }
        }
    }

    foreach ([$start, $arrive, $issue, $enter, $landing, $signOut] as $response) {
        $body = $response->getContent();

        expect(is_string($body) ? $body : '')->not->toContain($name);
    }

    expect(implode("\n", $lines))->not->toContain($name);

    $audited = '';

    foreach (AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get() as $entry) {
        $audited .= json_encode($entry->getAttributes(), JSON_THROW_ON_ERROR);
        $audited .= json_encode([$entry->actor_label, $entry->reason, $entry->context], JSON_THROW_ON_ERROR);
    }

    // Something was audited — a handoff that wrote nothing would pass the line
    // below for the wrong reason.
    expect($audited)->not->toBe('')
        ->and($audited)->not->toContain($name);
});

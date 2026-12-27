<?php

declare(strict_types=1);

use OpenTibbStack\Core\Audit\Actor;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\HandoffTokens;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * What the handoff writes to the audit log (Phase 2 deliverable 3, decisions
 * 0016, 0022 and 0024, task T10).
 *
 * Two entries, and they are the first identity entries in Phase 2 to carry a
 * `tenant_id`: every task T14 entry had none, because there was no practice host
 * to be on.
 *
 * ## The two actors are resolved differently, on purpose
 *
 * `identity.handoff_exchanged` is written at an instant when **nobody is signed
 * in** — before `Auth::login()`, so that an unwritable landlord leaves nobody
 * signed in — so it is pinned to the arriving account through
 * `Audit\ActingIdentity`, which decision 0022 section 3 lets only
 * `Identity\SignInSession` call. `identity.handoff_issued` is written on the
 * central host while the person **is** signed in, so it is not pinned and must
 * not be: a pin that was not needed is a pin somebody copies to a place where it
 * is wrong.
 *
 * ## What a test can see of the second one, and what it cannot
 *
 * `Audit\ActorResolver`'s order is the pinned identity, then the console, then
 * the signed-in account. The whole suite runs with `runningInConsole()` true, so
 * an **unpinned** entry written by a feature test resolves to the `cli` actor,
 * and the signed-in branch is unreachable here. That is the same limitation
 * MASTERPLAN already records for a queued job's entries, and it is a property of
 * the test runner rather than of the code: under PHP-FPM the console branch is
 * false and the issue entry carries the signed-in account.
 *
 * So what is asserted below is that the issue entry is **not pinned** — which is
 * the design decision — and the resolver's own ordering is proved where it can
 * be, in `packages/core/tests/Unit/ActorResolverTest.php`.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

/**
 * The audit entries written after a point, in order.
 *
 * @return list<AuditEntry>
 */
function t10Entries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

/**
 * The one entry with this action, or null.
 */
function t10Entry(int $baseline, string $action): ?AuditEntry
{
    foreach (t10Entries($baseline) as $entry) {
        if ($entry->action === $action) {
            return $entry;
        }
    }

    return null;
}

it('audits the issue, carrying the practice', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $floor = (int) AuditEntry::query()->max('id');

    expect($this->handoffStart($membership))->not->toBeNull();

    $arrival = $this->handoffArrive($tenant);

    expect($this->handoffIssue($arrival['handle']))->not->toBeNull();

    $entry = t10Entry($floor, HandoffTokens::AUDIT_ACTION_ISSUED);

    expect($entry)->not->toBeNull()
        ->and($entry->subject_type)->toBe(HandoffTokens::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->getKey())
        ->and($entry->tenant_id)->toBe($tenant->getKey())
        // Not pinned: see the file docblock. Under the test runner the console
        // branch answers, which is what this asserts; under PHP-FPM the same
        // unpinned write resolves to the signed-in account.
        ->and($entry->actor_type)->toBe(ActorType::Cli);
});

it('audits the exchange under the arriving account, carrying the practice', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $floor = (int) AuditEntry::query()->max('id');

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();

    $entry = t10Entry($floor, SignInSession::AUDIT_ACTION_HANDOFF);

    expect($entry)->not->toBeNull()
        ->and($entry->subject_type)->toBe(SignInSession::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->getKey())
        ->and($entry->tenant_id)->toBe($tenant->getKey())
        ->and($entry->actor_type)->toBe(ActorType::User)
        ->and($entry->actor_id)->toBe((int) $identity->getKey())
        // Decision 0022 section 2: the label is `identity:<id>` and never an
        // address. An audit row is never updated, never re-wrapped and never
        // pruned, so an address written here is permanent personal data no
        // erasure path in OTS can reach.
        ->and($entry->actor_label)->toBe(Actor::USER_LABEL_PREFIX.$identity->getKey())
        ->and($entry->actor_label)->not->toContain('@');
});

it('carries which kind of factor passed, and nothing else', function (): void {
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice();
    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    $floor = (int) AuditEntry::query()->max('id');

    $this->handoffEnter($tenant, $token);

    $entry = t10Entry($floor, SignInSession::AUDIT_ACTION_HANDOFF);

    expect($entry?->context)->toBe(['second_factor' => 'totp']);
});

it('puts no token, no selector, no handle and no practice name in any column', function (): void {
    // AGENTS.md rules 11 and 12, and decision 0015. The whole row is read back
    // through the model, casts and all, and searched for every value this flow
    // handled.
    [$identity] = $this->totpSignedIn();

    $tenant = $this->handoffPractice('secretpractice');
    $membership = $this->handoffMembership($identity, $tenant);

    $this->handoffStart($membership);
    $arrival = $this->handoffArrive($tenant);
    $issued = $this->handoffIssue($arrival['handle']);

    $floor = (int) AuditEntry::query()->max('id');

    $this->handoffEnter($tenant, $issued['token']);

    $rows = $this->handoffRows((int) $identity->getKey());

    $haystack = '';

    foreach (t10Entries($floor - 1) as $entry) {
        $haystack .= json_encode($entry->getAttributes(), JSON_THROW_ON_ERROR);
        $haystack .= json_encode([
            $entry->actor_label,
            $entry->reason,
            $entry->context,
        ], JSON_THROW_ON_ERROR);
    }

    expect($haystack)->not->toContain($issued['token'])
        ->and($haystack)->not->toContain($arrival['handle'])
        ->and($haystack)->not->toContain($rows[0]->selector)
        ->and($haystack)->not->toContain($rows[0]->token_hash)
        ->and($haystack)->not->toContain('secretpractice')
        ->and($haystack)->not->toContain('Practice secretpractice')
        ->and($haystack)->not->toContain('example.invalid');
});

it('audits a sign-out on a practice host under the departing account', function (): void {
    // The shared-browser case: one person leaves this browser and another
    // arrives. It must not be silent — somebody reading the log has to be able to
    // see both halves, in that order.
    //
    // The arriving person is enrolled first and their token is minted through the
    // real issue service rather than through the central screens, because in this
    // suite the central and practice sessions are one attribute bag: signing the
    // second person in centrally would clear the guard the first person holds,
    // which is exactly the branch under test. In production the two sessions are
    // separate cookies on separate hosts and the branch is reached by an ordinary
    // sign-in. See Tests\Support\HandoffFixtures.
    [$arriving] = $this->totpSignedIn('arriving');
    [$leaving] = $this->totpSignedIn('leaving');

    $tenant = $this->handoffPractice();
    $leavingMembership = $this->handoffMembership($leaving, $tenant);
    $this->handoffMembership($arriving, $tenant);

    $firstToken = $this->handoffToken($leavingMembership, $tenant);

    expect($this->handoffEnter($tenant, $firstToken)['entered'])->toBeTrue();

    // A fresh browser leg on the practice host, and the arriving person's token
    // bound to the handle it mints.
    $arrival = $this->handoffArrive($tenant);

    $secondToken = $this->handoffIssueFor($arriving, $tenant, $arrival['handle']);

    expect($secondToken)->not->toBeNull();

    $floor = (int) AuditEntry::query()->max('id');

    expect($this->handoffEnter($tenant, $secondToken)['entered'])->toBeTrue();

    $actions = array_map(
        static fn (AuditEntry $entry): string => $entry->action,
        t10Entries($floor),
    );

    // The exchange is audited inside its transaction, before the guard; the
    // sign-out happens after that transaction has committed. So the exchange
    // entry comes first, which is also the order the two facts happened in from
    // the platform's point of view.
    expect($actions)->toBe([
        SignInSession::AUDIT_ACTION_HANDOFF,
        SignInSession::AUDIT_ACTION_SIGNED_OUT,
    ]);

    $signOut = t10Entry($floor, SignInSession::AUDIT_ACTION_SIGNED_OUT);

    expect($signOut?->subject_id)->toBe((string) $leaving->getKey())
        ->and($signOut?->actor_id)->toBe((int) $leaving->getKey())
        ->and($signOut?->tenant_id)->toBe($tenant->getKey());
});

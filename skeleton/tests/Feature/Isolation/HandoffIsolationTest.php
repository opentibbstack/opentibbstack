<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Tenancy\SessionCookieScope;
use OpenTibbStack\Core\Tenancy\TenantCachePrefix;
use Tests\Support\HandoffFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Two practices, and the handoff between them (AGENTS.md rule 9, Phase 2
 * deliverable 3, decision 0024, task T10).
 *
 * Rule 9: "Every feature that touches tenant data ships with a test proving
 * tenant A cannot see or change tenant B's data." The handoff touches no tenant
 * data at all — the token row, the identity, the membership and both audit
 * entries are landlord rows, and the session is in Redis — but it is the thing
 * that decides **which practice a browser is inside**, which is one step
 * upstream of every rule-9 question anybody will ask later.
 *
 * The isolation registry gains no entry, and that is considered rather than
 * forgotten: a registry entry is for a per-tenant *resource* with a switch task,
 * and this task adds a landlord table. Sessions, the one resource the handoff
 * does touch, are already a proved surface
 * (`Tenancy\SwitchTenantSession`), and the two properties that make a practice
 * session local to its practice — a host-only cookie and a per-tenant key space
 * — are asserted below rather than assumed.
 *
 * ## What cannot be expressed here, and where it is
 *
 * A browser holding two practice sessions at once. In this suite the session
 * store is one in-memory attribute bag for the whole test, so "signed into X and
 * into Y" is not a state a test can hold. What is asserted instead is the two
 * mechanisms that give a real browser separate sessions, each read from the
 * running configuration. The cross-practice **refusals** need no second session
 * and are asserted directly.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, HandoffFixtures::class);

it('refuses a token minted for one practice on the other', function (): void {
    [$identity] = $this->totpSignedIn();

    $alpha = $this->handoffPractice('alpha');
    $bravo = $this->handoffPractice('bravo');

    $alphaMembership = $this->handoffMembership($identity, $alpha);
    $this->handoffMembership($identity, $bravo);

    $token = $this->handoffToken($alphaMembership, $alpha);

    // A legitimate arrival on the other practice, so the handle is live there
    // and what refuses is the practice the row names.
    $this->handoffArrive($bravo);

    expect($this->handoffEnter($bravo, $token)['entered'])->toBeFalse()
        // Unspent, so the person can still use it where it belongs.
        ->and($this->handoffRows((int) $identity->getKey())[0]->used_at)->toBeNull();

    // It is not usable on its own practice afterwards either, and that is the
    // binding doing its job rather than a second rule: arriving anywhere mints a
    // fresh handle, so the handle this token was bound to is gone. The person
    // presses the button again and gets a new token, which is one extra click
    // in a case that only arises when somebody has been sent a link.
    expect($this->handoffEnter($alpha, $token)['entered'])->toBeFalse();
});

it('refuses a token for a practice the person does not belong to', function (): void {
    // The membership is the landlord-side half of access, asked before any grant
    // row in a tenant database is read. No membership, no token, and the other
    // practice's existence is never confirmed.
    [$identity] = $this->totpSignedIn();

    $mine = $this->handoffPractice('alpha');
    $theirs = $this->handoffPractice('bravo');

    $this->handoffMembership($identity, $mine);

    $handle = $this->handoffArrive($theirs)['handle'];

    // Nothing remembered the other practice, because leg 1 never admitted it.
    expect($this->handoffIssue($handle))->toBeNull();

    expect($this->handoffIssueFor(
        $identity,
        $theirs,
        $handle,
    ))->toBeNull();
});

it('writes each practice into its own audit entries and no others', function (): void {
    [$identity] = $this->totpSignedIn();

    $alpha = $this->handoffPractice('alpha');
    $bravo = $this->handoffPractice('bravo');

    $alphaMembership = $this->handoffMembership($identity, $alpha);
    $bravoMembership = $this->handoffMembership($identity, $bravo);

    $floor = (int) AuditEntry::query()->max('id');

    $alphaToken = $this->handoffToken($alphaMembership, $alpha);
    $this->handoffEnter($alpha, $alphaToken);

    $bravoToken = $this->handoffToken($bravoMembership, $bravo);
    $this->handoffEnter($bravo, $bravoToken);

    $entries = AuditEntry::query()
        ->where('id', '>', $floor)
        ->where('action', SignInSession::AUDIT_ACTION_HANDOFF)
        ->orderBy('id')
        ->get();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->tenant_id)->toBe($alpha->getKey())
        ->and($entries[1]->tenant_id)->toBe($bravo->getKey());
});

it('sweeps only the rows of the identity being served, across practices', function (): void {
    // The cleanup is keyed by identity and not by practice, so entering one
    // practice must not remove a live token for another.
    [$identity] = $this->totpSignedIn();

    $alpha = $this->handoffPractice('alpha');
    $bravo = $this->handoffPractice('bravo');

    $alphaMembership = $this->handoffMembership($identity, $alpha);
    $bravoMembership = $this->handoffMembership($identity, $bravo);

    $this->handoffToken($alphaMembership, $alpha);
    $this->handoffToken($bravoMembership, $bravo);

    $rows = $this->handoffRows((int) $identity->getKey());

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->tenant_id)->toBe($alpha->getKey())
        ->and($rows[1]->tenant_id)->toBe($bravo->getKey());
});

it('refuses the practice landing of one practice to a session established on the other', function (): void {
    // The bare `ots.practice` declaration asks for a membership of the current
    // practice and not merely for an identity, so a session is local to the
    // practice its membership names even before the cookie rules are considered.
    Route::middleware('ots.practice')
        ->get('/t10iso/inside', static fn (): string => 'inside');

    [$identity] = $this->totpSignedIn();

    $alpha = $this->handoffPractice('alpha');
    $this->handoffPractice('bravo');

    $membership = $this->handoffMembership($identity, $alpha);

    $token = $this->handoffToken($membership, $alpha);

    expect($this->handoffEnter($alpha, $token)['entered'])->toBeTrue();

    $this->get('http://alpha.ots.test/t10iso/inside')->assertOk();
    $this->get('http://bravo.ots.test/t10iso/inside')->assertNotFound();
});

it('keeps a practice session on its own host', function (): void {
    // The first of the two mechanisms. `session.domain` unset means the cookie is
    // host-only: the browser returns it to the exact host that set it and to
    // nothing else, so a session on one practice is never sent to another or to
    // a central host. `SessionCookieScope` refuses to boot otherwise, including
    // on an empty value.
    expect(config(SessionCookieScope::CONFIG_KEY))->toBeNull();

    $this->handoffPractice('alpha');

    $cookie = collect($this->get('http://alpha.ots.test/')->headers->getCookies())
        ->first(static fn ($candidate): bool => $candidate->getName() === config('session.cookie'));

    // No Domain attribute at all, which is what host-only means. Symfony answers
    // null for a cookie that carries none.
    expect($cookie)->not->toBeNull()
        ->and($cookie->getDomain())->toBeNull();
});

it('keeps each practice session in its own key space', function (): void {
    // The second mechanism. `Tenancy\SwitchTenantSession` sets the session
    // store's prefix per tenant, so a session id minted on one practice resolves
    // to nothing on another even if a cookie somehow crossed.
    $alpha = $this->handoffPractice('alpha');
    $bravo = $this->handoffPractice('bravo');

    expect(TenantCachePrefix::forTenant($alpha))
        ->not->toBe(TenantCachePrefix::forTenant($bravo))
        ->and(TenantCachePrefix::forTenant($alpha))
        ->not->toBe(TenantCachePrefix::CENTRAL);
});

it('leaves every other host signed in when one signs out, which task T17 owes', function (): void {
    // Stated as a gap, not as a feature, so the day task T17 ships sign-out
    // everywhere this test fails and says what to do — the shape
    // Tests\Isolation\PendingSurface uses for an unwired surface.
    //
    // Cookies are host-only and practice sessions sit in per-tenant key spaces,
    // both asserted above, so ending one session reaches nothing else: somebody
    // who has entered two practices and the central host holds three
    // independent sessions. There is no session index, and Laravel's
    // AuthenticateSession is not in the stack.
    $kernel = app(Kernel::class);

    expect($kernel)->toBeInstanceOf(FoundationKernel::class);

    $global = (new ReflectionClass($kernel))->getProperty('middleware')->getValue($kernel);

    expect($global)->not->toContain(AuthenticateSession::class);
});

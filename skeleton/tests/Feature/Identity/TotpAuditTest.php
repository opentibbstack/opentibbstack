<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SignInUnavailable;
use OpenTibbStack\Core\Identity\VerifyTotp;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * What the second factor audits, and what it does not (Phase 2 deliverable 5,
 * decisions 0007, 0016 and 0020, AGENTS.md rules 18 to 20, task T12).
 *
 * Two actions: `identity.totp_enrolled` when enrolment is confirmed and
 * `identity.totp_verified` when a code is accepted at sign-in. Both name the
 * identity by `subject_id` with `tenant_id` null, and no secret, no code and no
 * address reaches any column.
 *
 * **A refused code writes nothing**, which is a deliberate omission and not an
 * oversight — the reasoning is task T9's, and it is worse here, because guessing
 * a six-digit code is high volume by nature. Task T18 owns the failed-attempt
 * record together with the rate limit that makes it bounded.
 *
 * Every assertion counts entries after `$this->landlordAuditBaseline` or after a
 * floor taken inside the test, never an absolute count.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

/**
 * The audit entries written after a point, in order.
 *
 * @return list<AuditEntry>
 */
function t12Entries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

/**
 * The highest audit id right now, as a floor for one request.
 */
function t12Floor(): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table(AuditEntry::TABLE)->max('id');
}

it('audits a confirmed enrolment by id, with no secret and no address anywhere', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    // After the fixture and after the GET: showing a secret is not an enrolment,
    // and nothing is audited until a code confirms it.
    $floor = t12Floor();

    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])->assertOk();

    $entries = t12Entries($floor);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->action)->toBe(VerifyTotp::AUDIT_ACTION_ENROLLED)
        ->and($entry->subject_type)->toBe(VerifyTotp::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->id)
        // An identity belongs to the platform and not to a practice.
        ->and($entry->tenant_id)->toBeNull()
        // The slug is fixed, so that the day task T13 writes `passkey` the two are
        // told apart in the log rather than inferred from a missing key.
        ->and($entry->context)->toBe(['second_factor' => VerifyTotp::SECOND_FACTOR]);

    $raw = DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->where('id', $entry->id)
        ->first();

    expect(json_encode($raw))->not->toContain($secret)
        ->and(json_encode($raw))->not->toContain('example.invalid')
        ->and(json_encode($raw))->not->toContain('correct horse battery');
});

it('shows a secret without auditing anything, however many times it is reloaded', function (): void {
    $this->totpPendingIdentity();

    $floor = t12Floor();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();
    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();
    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    // Nothing is usable until it is confirmed, and an entry per page view would
    // append three rows to an append-only table for one enrolment.
    expect(t12Entries($floor))->toBe([]);
});

it('audits an accepted code at sign-in', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->totpSignIn();

    $floor = t12Floor();

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret)])->assertOk();

    $entries = t12Entries($floor);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(VerifyTotp::AUDIT_ACTION_VERIFIED)
        ->and($entries[0]->subject_type)->toBe(VerifyTotp::AUDIT_SUBJECT)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id)
        ->and($entries[0]->tenant_id)->toBeNull()
        ->and($entries[0]->context)->toBe(['second_factor' => VerifyTotp::SECOND_FACTOR]);
});

it('writes nothing for a refused code, however it is refused', function (
    string $case,
    bool $enrolled,
    string $code,
): void {
    if ($enrolled) {
        [, $secret] = $this->totpEnrolled();

        $this->post('http://ots.test/sign-out');
        $this->totpSignIn();
    } else {
        $this->totpPendingIdentity();

        $secret = '';
    }

    $submitted = match ($code) {
        'spent' => $this->totpCode($secret),
        'wrong' => $enrolled ? $this->totpCode($secret, 2) : '123456',
        default => $code,
    };

    $floor = t12Floor();

    $this->post('http://ots.test/sign-in/totp', ['code' => $submitted])->assertStatus(422);

    // An unauthenticated POST that appends to an append-only table, with no rate
    // limit until task T18 and no way to prune the table by design, is an
    // unbounded growth path reachable by anyone who can reach this host.
    expect(t12Entries($floor))->toBe([])
        ->and($case)->toBeString();
})->with([
    ['no factor enrolled', false, 'wrong'],
    ['a wrong code', true, 'wrong'],
    ['a code already spent at enrolment', true, 'spent'],
    ['a value that is not six digits', true, 'abcdef'],
]);

it('writes nothing for a request the middleware refuses', function (): void {
    $floor = $this->landlordAuditBaseline;

    $this->post('http://ots.test/sign-in/totp', ['code' => '123456'])->assertRedirect('/sign-in');

    expect(t12Entries($floor))->toBe([]);
});

it('does not confirm an enrolment that cannot be audited', function (): void {
    $identity = $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    // The audit log is the one thing allowed to fail an accepted code: rule 18
    // puts the write and its entry in one transaction, so a code that cannot be
    // recorded did not happen.
    $this->app->bind(WritesAudit::class, fn (): WritesAudit => new class implements WritesAudit
    {
        public function write(
            string $action,
            string $subjectType,
            ?string $subjectId = null,
            ?int $tenantId = null,
            ?string $reason = null,
            array $context = [],
        ): void {
            throw new RuntimeException('no audit log');
        }
    });

    $this->app->forgetInstance(VerifyTotp::class);
    $this->app->forgetInstance(VerifiesSecondFactor::class);

    $response = $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret)]);

    $response->assertStatus(503)
        ->assertSee(SignInUnavailable::MESSAGE)
        // Never the refusal sentence: the code was right, and saying otherwise
        // would send somebody to retype a correct one.
        ->assertDontSee('not correct');

    $factor = $this->totpFactor((int) $identity->id);

    // The transaction rolled back, so the step was not spent and the enrolment is
    // still pending.
    expect($factor?->isConfirmed())->toBeFalse()
        ->and($factor?->last_step)->toBeNull()
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

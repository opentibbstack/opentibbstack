<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesPasskeys;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SignInUnavailable;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * What a passkey audits, and what it does not (Phase 2 deliverable 5, decisions
 * 0007, 0016 and 0021, AGENTS.md rules 18 to 20, task T13).
 *
 * Two actions for the two things that happen — `identity.passkey_enrolled` and
 * `identity.passkey_verified` — and one for the single refusal worth recording,
 * `identity.passkey_counter_regressed`, which PasskeyCounterTest covers.
 *
 * Task T14 added a third thing that can happen inside the enrolment transaction:
 * an unconfirmed authenticator enrolment is discarded when a credential is stored
 * (`identity.totp_enrolment_discarded`, decision 0023 section 8), which
 * EnrolmentRaceTest covers. It also made sure a stale pending session never
 * reaches the counter-regression action, which CredentialVersionTest asserts
 * beside a real regression.
 *
 * **Every other refused ceremony writes nothing**, the reasoning task T9 and task
 * T12 give: decision 0007 does not require auditing a refusal, AGENTS.md rule 18
 * lists a login rather than a refused one, and an unauthenticated POST appending
 * to an append-only table with no rate limit until task T18 is an unbounded growth
 * path.
 *
 * No credential id, public key, label, challenge or raw response reaches an entry
 * in any column.
 *
 * Every assertion counts after $this->landlordAuditBaseline or a floor taken
 * inside the test, never an absolute count.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

beforeEach(function (): void {
    $this->enablePasskeys();
});

/**
 * The audit entries written after a point, in order.
 *
 * @return list<AuditEntry>
 */
function t13Entries(int $floor): array
{
    return AuditEntry::query()->where('id', '>', $floor)->orderBy('id')->get()->all();
}

function t13Floor(): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table(AuditEntry::TABLE)->max('id');
}

it('audits a registration by id, with no credential, key or label anywhere', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    // After the GET: showing a ceremony's options is not an enrolment, and
    // nothing is audited until a response verifies.
    $floor = t13Floor();

    $authenticator = PasskeyAuthenticator::create();
    $label = 'Audited key';

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => $label,
        'response' => $authenticator->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    $entries = t13Entries($floor);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->action)->toBe(VerifyPasskey::AUDIT_ACTION_ENROLLED)
        ->and($entry->subject_type)->toBe(VerifyPasskey::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $identity->id)
        // An identity belongs to the platform and not to a practice.
        ->and($entry->tenant_id)->toBeNull()
        // The slug is fixed, so the audit viewer tells the two factors apart
        // rather than inferring from a missing key.
        ->and($entry->context)->toBe(['second_factor' => VerifyPasskey::SECOND_FACTOR]);

    $raw = (string) json_encode(
        DB::connection(LandlordMigrations::CONNECTION)
            ->table(AuditEntry::TABLE)
            ->where('id', $entry->id)
            ->first(),
    );

    expect(str_contains($raw, $label))->toBeFalse()
        ->and(str_contains($raw, PasskeyAuthenticator::base64url($authenticator->credentialId)))->toBeFalse()
        ->and(str_contains($raw, 'example.invalid'))->toBeFalse()
        ->and(str_contains($raw, self::PASSWORD))->toBeFalse();
});

it('shows a ceremony without auditing anything, however many times it is reloaded', function (): void {
    $this->totpIdentity();
    $this->passkeySignIn();

    $floor = t13Floor();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    // Nothing is usable until a response verifies, and an entry per page view
    // would append three rows to an append-only table for one enrolment.
    expect(t13Entries($floor))->toBe([]);
});

it('audits an accepted assertion at sign-in', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $floor = t13Floor();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 3,
            userHandle: (string) $identityId,
        ),
    ])->assertOk();

    $entries = t13Entries($floor);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(VerifyPasskey::AUDIT_ACTION_VERIFIED)
        ->and($entries[0]->subject_type)->toBe(VerifyPasskey::AUDIT_SUBJECT)
        ->and($entries[0]->subject_id)->toBe((string) $identityId)
        ->and($entries[0]->tenant_id)->toBeNull()
        ->and($entries[0]->context)->toBe(['second_factor' => VerifyPasskey::SECOND_FACTOR]);
});

it('writes nothing for a refused ceremony, however it is refused', function (string $case, Closure $build): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $floor = t13Floor();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $build($authenticator, $this->passkeyChallenge(), $identityId),
    ])->assertStatus(422);

    // The one audited refusal is a counter regression, which needs a valid
    // signature over a live challenge and is therefore bounded by possession of
    // the private key. None of these is that.
    expect(t13Entries($floor))->toBe([])
        ->and($case)->toBeString();
})->with([
    ['a wrong origin', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'https://evil.example.invalid', 3, (string) $id,
    )],
    ['a bad signature', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'https://auth.ots.test', 3, (string) $id, signatureOverride: random_bytes(70),
    )],
    ['a challenge that was never issued', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        random_bytes(32), 'auth.ots.test', 'https://auth.ots.test', 3, (string) $id,
    )],
    ['nothing that is JSON at all', fn (): string => 'not json'],
]);

it('writes nothing for a request the middleware refuses', function (): void {
    $floor = $this->landlordAuditBaseline;

    // The neutral page and not a redirect, because the request asks for JSON: a
    // redirect to an HTML form is not an answer a fetch() can use.
    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', ['response' => '{}'])->assertNotFound();

    expect(t13Entries($floor))->toBe([]);
});

it('does not store a credential that cannot be audited', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    // The audit log is the one thing allowed to fail an accepted ceremony: rule 18
    // puts the write and its entry in one transaction, so a credential that cannot
    // be recorded was not registered.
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

    $this->app->forgetInstance(VerifyPasskey::class);
    $this->app->forgetInstance(VerifiesPasskeys::class);

    $response = $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Unrecordable',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ]);

    $response->assertStatus(503)->assertSee(SignInUnavailable::MESSAGE);

    // The transaction rolled back, so nothing is stored and the session is not
    // marked.
    expect(PasskeyFactor::query()->where('identity_id', $identity->id)->first())->toBeNull()
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

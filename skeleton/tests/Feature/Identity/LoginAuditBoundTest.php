<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Encryption\AddressPseudonym;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Identity\AttemptCounter;
use OpenTibbStack\Core\Identity\LoginGuard;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TestRedisKeyspace;
use Tests\Support\TotpFixtures;

/*
 * The refused-attempt record is bounded by construction (MASTERPLAN Phase 2
 * deliverable 14, decision 0027, task T18).
 *
 * MASTERPLAN's task T9 row says why there was none before: "an unauthenticated
 * POST appending to an append-only table, with no rate limit, is an unbounded
 * growth path, and the table is never pruned by design". `landlord_audit` is
 * append-only (decision 0016 section 2, AGENTS.md rule 20), so the record T18
 * owes has to be bounded by how it is written rather than by anything cleaning up
 * afterwards.
 *
 * Three rules make it bounded, and this file is each of them:
 *
 *  - one entry when a wait **starts or grows**, never one per attempt;
 *  - **no entry at all** for an address that holds no account, because there is
 *    nothing to name and a dictionary run across a million addresses would
 *    otherwise be five million rows;
 *  - nothing from a ceiling, ever.
 *
 * And the fourth rule, which is rule 11 rather than a bound: no address, readable
 * or as a plain digest, reaches a Redis key, a log line or an audit row.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs. Audit assertions read $this->landlordAuditBaseline
 * and never an absolute count.
 */

uses(
    RollsBackLandlordRows::class,
    StampsSessions::class,
    TotpFixtures::class,
    RequiresRedis::class,
    ClearsLoginLimits::class,
);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
});

/**
 * The throttle entries written since a point.
 *
 * @return list<AuditEntry>
 */
function t18ThrottleEntries(int $baseline): array
{
    return AuditEntry::query()
        ->where('id', '>', $baseline)
        ->where('action', LoginGuard::AUDIT_ACTION_THROTTLED)
        ->orderBy('id')
        ->get()
        ->all();
}

it('writes one entry when a wait starts and not one per attempt', function (): void {
    $identity = $this->totpIdentity('bounded');

    $baseline = $this->landlordAuditBaseline;

    // Twenty attempts. Six are allowed, and exactly one of those six — the sixth —
    // is the charge that starts the wait. The other fourteen are refused during a
    // wait and write nothing at all.
    foreach (range(1, 20) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'bounded@example.invalid',
            'password' => 'not the password',
        ]);
    }

    $entries = t18ThrottleEntries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->subject_id)->toBe((string) $identity->id)
        ->and($entries[0]->subject_type)->toBe(LoginGuard::AUDIT_SUBJECT)
        ->and($entries[0]->tenant_id)->toBeNull()
        // A refused attempt proves nobody, so the actor is never pinned to the
        // account (decision 0022 section 3). Under the test runner
        // `runningInConsole()` is true and `Audit\ActorResolver` therefore answers
        // the `cli` actor, exactly as it does for `identity.handoff_issued` —
        // what is asserted is that it is not the account.
        ->and($entries[0]->actor_type)->toBe(ActorType::Cli)
        ->and($entries[0]->actor_id)->not->toBe($identity->id)
        ->and($entries[0]->context)->toBe([
            'stage' => LoginGuard::STAGE_PASSWORD,
            'wait' => 60,
        ]);
});

it('writes one more entry each time the wait grows and never more', function (): void {
    $this->totpIdentity('growing');

    $baseline = $this->landlordAuditBaseline;

    // Five free attempts, then one charge per step. The clock is moved past each
    // wait so the next charge is allowed and grows the ladder; a test that did not
    // move it would only ever see the first entry and would prove the bound by
    // accident.
    foreach (range(1, 5) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'growing@example.invalid',
            'password' => 'not the password',
        ]);
    }

    foreach ([60, 120, 240, 480, 900] as $wait) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'growing@example.invalid',
            'password' => 'not the password',
        ])->assertStatus(422);

        $this->travel($wait + 1)->seconds();
    }

    $entries = t18ThrottleEntries($baseline);

    expect($entries)->toHaveCount(5)
        ->and(array_map(static fn (AuditEntry $entry): mixed => $entry->context['wait'] ?? null, $entries))
        ->toBe([60, 120, 240, 480, 900]);
});

it('writes nothing at all for an address that holds no account', function (): void {
    $baseline = $this->landlordAuditBaseline;

    foreach (range(1, 20) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'nobody@example.invalid',
            'password' => 'not the password',
        ]);
    }

    // This is the bound that matters: there is no subject to name, nothing a
    // reader of the log could do with the row, and a dictionary attack would
    // otherwise write five entries per address it tried.
    expect(t18ThrottleEntries($baseline))->toBe([]);
});

it('writes nothing for a ceiling', function (): void {
    $this->totpPendingIdentity('ceiling');

    $baseline = $this->landlordAuditBaseline;

    // Past the enrolment page's ceiling. A ceiling is a cap on work rather than a
    // ladder: it never grows, so there is no "it grew" to record, and a key an
    // attacker can rotate must never write a row.
    foreach (range(1, AttemptCounter::CEILING_ENROLMENT_PAGE + 5) as $ignored) {
        $this->get('http://ots.test/sign-in/totp/enrol');
    }

    $this->get('http://ots.test/sign-in/totp/enrol')->assertStatus(429);

    expect(t18ThrottleEntries($baseline))->toBe([]);
});

it('names the second-factor stage on its own entry', function (): void {
    [$identity] = $this->totpEnrolled('stage');

    $baseline = $this->landlordAuditBaseline;

    foreach (range(1, 4) as $ignored) {
        $this->post('http://ots.test/sign-in/totp', ['code' => '000000']);
    }

    $entries = t18ThrottleEntries($baseline);

    // One action with three stages rather than three actions, which is decision
    // 0026 section 12's shape for the four causes of a session ending.
    expect($entries)->toHaveCount(1)
        ->and($entries[0]->context)->toBe([
            'stage' => LoginGuard::STAGE_SECOND_FACTOR,
            'wait' => 60,
        ])
        ->and($entries[0]->subject_id)->toBe((string) $identity->id);
});

it('puts no address, readable or digested, in any Redis key', function (): void {
    $this->totpIdentity('secret');

    $prefix = TestRedisKeyspace::prefix();

    foreach (range(1, 6) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'secret@example.invalid',
            'password' => 'not the password',
        ]);
    }

    $connection = Redis::connection(MigrationLock::CONNECTION);

    $keys = [];
    $cursor = '0';

    do {
        $answer = $connection->command('scan', [
            $cursor,
            ['match' => $prefix.AttemptCounter::KEY_PREFIX.'*', 'count' => 500],
        ]);

        [$cursor, $found] = is_array($answer) && count($answer) === 2 ? $answer : ['0', []];

        $cursor = (string) $cursor;

        foreach (is_array($found) ? $found : [] as $key) {
            $keys[] = (string) $key;
        }
    } while ($cursor !== '0');

    expect($keys)->not->toBe([]);

    foreach ($keys as $key) {
        expect($key)->not->toContain('secret@example.invalid')
            ->and($key)->not->toContain('secret')
            ->and($key)->not->toContain('example.invalid')
            // Not an unkeyed digest either: anybody who can read the keyspace
            // could otherwise confirm any address they can guess.
            ->and($key)->not->toContain(hash('sha256', 'secret@example.invalid'))
            ->and($key)->not->toContain(substr(hash('sha256', 'secret@example.invalid'), 0, 32))
            ->and($key)->not->toContain(md5('secret@example.invalid'));
    }
});

it('puts no address, readable or digested, in the log', function (): void {
    $identity = $this->totpIdentity('logaddress');

    $path = (string) tempnam(sys_get_temp_dir(), 'ots-t18-log-');

    config([
        'logging.default' => 't18',
        'logging.channels.t18' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'],
    ]);

    app()->forgetInstance('log');

    try {
        // Seven attempts: six charged, the sixth starting a wait, and the seventh
        // refused by it. A wait firing is the mechanism working, so
        // `bootstrap/app.php` does not report it at all — otherwise a stranger
        // with a script could fill the application log by asking for it.
        foreach (range(1, 7) as $ignored) {
            $this->post('http://ots.test/sign-in', [
                'email' => 'logaddress@example.invalid',
                'password' => 'not the password',
            ]);
        }

        // And the one line login protection really does write: the derivation key
        // is unusable, which outside local and testing is a boot refusal and here
        // is a 503. It names the **setting** (AGENTS.md rule 12).
        app()->instance(AddressPseudonym::class, new AddressPseudonym(new Repository([
            'ots' => ['pseudonym_key' => null],
        ])));

        foreach ([LoginGuard::class, VerifyCredentials::class, VerifiesCredentials::class] as $singleton) {
            app()->forgetInstance($singleton);
        }

        $this->post('http://ots.test/sign-in', [
            'email' => 'logaddress@example.invalid',
            'password' => 'not the password',
        ])->assertStatus(503);

        $log = (string) file_get_contents($path);

        expect($log)->toContain(AddressPseudonym::ENV_KEY)
            ->and($log)->not->toContain('logaddress')
            ->and($log)->not->toContain('example.invalid')
            ->and($log)->not->toContain(substr(hash('sha256', 'logaddress@example.invalid'), 0, 32))
            ->and($log)->not->toContain(md5('logaddress@example.invalid'))
            // Never the key itself, which the suite sets and which is a secret
            // even though this one protects nothing.
            ->and($log)->not->toContain((string) config(AddressPseudonym::CONFIG_KEY))
            ->and($identity->id)->not->toBeNull();
    } finally {
        @unlink($path);
    }
});

it('puts no address in any audit row it writes', function (): void {
    $this->totpIdentity('auditaddress');

    $baseline = $this->landlordAuditBaseline;

    foreach (range(1, 6) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'auditaddress@example.invalid',
            'password' => 'not the password',
        ]);
    }

    foreach (t18ThrottleEntries($baseline) as $entry) {
        $encoded = json_encode([
            $entry->action,
            $entry->subject_type,
            $entry->subject_id,
            $entry->actor_label,
            $entry->reason,
            $entry->context,
        ]);

        expect($encoded)->not->toContain('auditaddress')
            ->and($encoded)->not->toContain('example.invalid')
            ->and($encoded)->not->toContain(substr(hash('sha256', 'auditaddress@example.invalid'), 0, 32));
    }
});

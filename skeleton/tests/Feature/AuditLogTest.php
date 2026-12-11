<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Audit\AuditLog;
use OpenTibbStack\Core\Audit\OsUser;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\ActorType;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Writing an audit entry (AGENTS.md rules 18 to 20, task T-A2).
 *
 * The tests that matter most here are the ones about what the column holds: an
 * actor label, a reason, a context and an IP address are personal data, and
 * what proves they are protected is the raw column, read without the casts.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * The reason used throughout. Development data is fake.
 */
const AUDIT_REASON = 'the practice stopped paying in November';

function audit(): WritesAudit
{
    return app(WritesAudit::class);
}

/**
 * The newest entry.
 *
 * The harness rebuilds the schema by running ots:migrate-landlord, which audits
 * itself, so there is always one entry in the table before a test starts and no
 * way to remove it (see RefreshesLandlordDatabase::$landlordAuditBaseline). The
 * entry a test wrote is therefore the newest one, not the first.
 */
function loggedEntry(): AuditEntry
{
    return AuditEntry::query()->orderByDesc('id')->firstOrFail();
}

/**
 * How many entries have been written since the test began.
 */
function loggedCount(int $baseline): int
{
    return AuditEntry::query()->where('id', '>', $baseline)->count();
}

/**
 * The row exactly as the database holds it.
 *
 * @return array<string, mixed>
 */
function lastRawEntry(): array
{
    $row = DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->orderByDesc('id')
        ->first();

    return (array) $row;
}

it('writes one entry with everything the caller gave it', function (): void {
    audit()->write(
        action: 'tenant.state_changed',
        subjectType: 'tenant',
        subjectId: '7',
        tenantId: 7,
        reason: AUDIT_REASON,
        context: ['from' => 'active', 'to' => 'read-only'],
    );

    $entry = loggedEntry();

    expect($entry->action)->toBe('tenant.state_changed')
        ->and($entry->subject_type)->toBe('tenant')
        ->and($entry->subject_id)->toBe('7')
        ->and($entry->tenant_id)->toBe(7)
        ->and($entry->reason)->toBe(AUDIT_REASON)
        ->and($entry->context)->toBe(['from' => 'active', 'to' => 'read-only']);
});

it('resolves the actor itself, from the server', function (): void {
    // AGENTS.md rule 17: a caller that could name its own actor could name
    // somebody else's. The test suite runs in the console, so the actor is the
    // operating-system account behind it.
    audit()->write('landlord.migrated', 'landlord-database');

    $entry = loggedEntry();

    expect($entry->actor_type)->toBe(ActorType::Cli)
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->actor_label)->toBe(OsUser::forThisMachine()->label());
});

it('stores the actor label encrypted, not as the plaintext', function (): void {
    // Decision 0016. An operating-system account is a person's name often
    // enough that the schema cannot tell.
    audit()->write('landlord.migrated', 'landlord-database');

    $label = OsUser::forThisMachine()->label();
    $raw = (string) lastRawEntry()['actor_label'];

    expect($raw)->not->toBe($label)
        ->and($raw)->not->toContain($label)
        ->and(Crypt::decryptString($raw))->toBe($label);
});

it('stores the reason, the context and the IP address encrypted', function (): void {
    audit()->write(
        action: 'tenant.state_changed',
        subjectType: 'tenant',
        subjectId: '7',
        tenantId: 7,
        reason: AUDIT_REASON,
        context: ['from' => 'active', 'to' => 'read-only'],
    );

    $raw = lastRawEntry();

    expect((string) $raw['reason'])->not->toContain(AUDIT_REASON)
        ->and(Crypt::decryptString((string) $raw['reason']))->toBe(AUDIT_REASON)
        ->and((string) $raw['context'])->not->toContain('read-only')
        ->and(Crypt::decryptString((string) $raw['context']))->toBe('{"from":"active","to":"read-only"}');
});

it('keeps the encrypted columns out of the array and JSON forms of an entry', function (): void {
    audit()->write('tenant.state_changed', 'tenant', '7', 7, AUDIT_REASON, ['from' => 'active']);

    $entry = loggedEntry();

    expect($entry->toArray())->not->toHaveKeys(['actor_label', 'reason', 'context', 'ip'])
        ->and($entry->toJson())->not->toContain(AUDIT_REASON);
});

it('records no IP address for a console action', function (): void {
    // A command comes from no address. A placeholder would be a value that
    // looks like an address and is not.
    audit()->write('landlord.migrated', 'landlord-database');

    expect(lastRawEntry()['ip'])->toBeNull()
        ->and(loggedEntry()->ip)->toBeNull();
});

it('writes the key reference of the key it used', function (): void {
    // Null is the application key, which until Phase 3 is APP_KEY. Phase 3
    // writes new rows under the platform key and keeps APP_KEY as a read key;
    // no row is ever re-wrapped, because that would mean an UPDATE.
    audit()->write('landlord.migrated', 'landlord-database');

    expect(lastRawEntry()['key_ref'])->toBeNull();
});

it('stores the time in UTC, to the microsecond', function (): void {
    audit()->write('landlord.migrated', 'landlord-database');

    $raw = (string) lastRawEntry()['occurred_at'];
    $entry = loggedEntry();

    expect($raw)->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/')
        ->and($entry->occurred_at->getTimezone()->getName())->toBe('UTC')
        ->and($entry->occurred_at->diffInSeconds(now(), absolute: true))->toBeLessThan(10);
});

it('gives two entries written in the same second an order', function (): void {
    // The reason the column is datetime(6) and the model's date format carries
    // microseconds: without both, this is a coin toss.
    audit()->write('landlord.migrated', 'landlord-database');
    audit()->write('landlord.migrated', 'landlord-database');

    $times = DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->where('id', '>', $this->landlordAuditBaseline)
        ->orderBy('id')
        ->pluck('occurred_at')
        ->all();

    expect($times)->toHaveCount(2)
        ->and($times[0])->not->toBe($times[1]);
});

it('stores an empty context as an empty document', function (): void {
    audit()->write('landlord.migrated', 'landlord-database');

    expect(loggedEntry()->context)->toBe([])
        // An empty PHP array encodes as a JSON array, not as an object. The
        // column holds a document either way, and the cast reads both back as
        // an array.
        ->and(Crypt::decryptString((string) lastRawEntry()['context']))->toBe('[]');
});

it('refuses to write an entry it cannot store properly', function (callable $call): void {
    expect($call)->toThrow(InvalidArgumentException::class)
        ->and(loggedCount($this->landlordAuditBaseline))->toBe(0);
})->with([
    'an action that is not a name' => [fn () => audit()->write('Nonsense!', 'tenant')],
    'a subject type that is a class name' => [
        fn () => audit()->write('tenant.created', 'OpenTibbStack\\Core\\Models\\Landlord\\Tenant'),
    ],
    // `$` matches immediately before a final newline as well as at the end of
    // the subject, so a pattern anchored with `$` and no `D` modifier accepts a
    // valid slug with one appended (task T12b).
    'a subject type with a trailing newline' => [fn () => audit()->write('tenant.created', "tenant\n")],
    'a context holding a credential' => [
        fn () => audit()->write('tenant.created', 'tenant', null, null, null, ['db_password' => 'hunter2']),
    ],
    'a context holding a model' => [
        fn () => audit()->write('tenant.created', 'tenant', null, null, null, ['tenant' => new Tenant]),
    ],
]);

it('fails the audited change when the entry cannot be written', function (): void {
    // AGENTS.md rule 18: a change that commits without its entry is exactly
    // what the rule forbids. On the landlord side the two share a transaction,
    // so neither lands without the other.
    $write = function (): void {
        DB::connection(LandlordMigrations::CONNECTION)->transaction(function (): void {
            $tenant = new Tenant;

            $tenant->forceFill([
                'name' => 'Demo Practice',
                'subdomain' => 'demo',
                'database' => 'ots_t_1',
                'db_username' => 'ots_t_1',
                'db_password' => 'not-the-real-password',
                'state' => TenantState::Active,
            ])->save();

            audit()->write('Nonsense!', 'tenant', (string) $tenant->getKey());
        });
    };

    expect($write)->toThrow(InvalidArgumentException::class)
        ->and(Tenant::query()->count())->toBe(0)
        ->and(loggedCount($this->landlordAuditBaseline))->toBe(0);
});

it('writes the change and the entry together when both succeed', function (): void {
    DB::connection(LandlordMigrations::CONNECTION)->transaction(function (): void {
        $tenant = new Tenant;

        $tenant->forceFill([
            'name' => 'Demo Practice',
            'subdomain' => 'demo',
            'database' => 'ots_t_1',
            'db_username' => 'ots_t_1',
            'db_password' => 'not-the-real-password',
            'state' => TenantState::Active,
        ])->save();

        audit()->write(
            action: 'tenant.created',
            subjectType: 'tenant',
            subjectId: (string) $tenant->getKey(),
            tenantId: (int) $tenant->getKey(),
            context: ['subdomain' => 'demo'],
        );
    });

    expect(Tenant::query()->count())->toBe(1)
        ->and(loggedCount($this->landlordAuditBaseline))->toBe(1)
        ->and(loggedEntry()->tenant_id)->toBe(Tenant::query()->firstOrFail()->getKey());
});

it('is one singleton, reachable by contract and by class', function (): void {
    expect(app(WritesAudit::class))->toBeInstanceOf(AuditLog::class)
        ->and(app(WritesAudit::class))->toBe(app(AuditLog::class));
});

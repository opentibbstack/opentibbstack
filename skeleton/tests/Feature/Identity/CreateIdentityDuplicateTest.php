<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use OpenTibbStack\Core\Console\CreateIdentityCommand;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\IdentityCreationRefusal;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * A duplicate address is reported by row id, and the address reaches nothing
 * (Phase 2 deliverable 1, decision 0017, task T2a).
 *
 * These are the two tests task T1 could not write and recorded against this task:
 * "Reporting a duplicate by row id, and proving no address reaches a log line or
 * an exception message, belongs with the task that ships the first write path and
 * therefore owns the reporting — task T2a"
 * (tests/Feature/Identity/IdentityEmailUniquenessTest.php).
 *
 * Every duplicate here is a **real** one: a second row is offered to the real
 * unique index on `identities.email` and MySQL refuses it with error 1062. The
 * writer has no "does it already exist" pre-check, so there is no path that
 * reports a duplicate without the index having refused one.
 *
 * ## Why the driver's message is the thing being kept out
 *
 * MySQL builds its 1062 message out of the value that collided, and on this
 * column that value is an email address. T12b's
 * `mask_bindings_in_exception_messages` does not help: it masks the bindings
 * Laravel substitutes, not the driver's own reason — QueryExceptionMaskingTest
 * proves exactly that by watching `no_such_column` survive while the binding is
 * masked. The first test below asserts that the raw exception really does carry
 * the address, because a test that only checked the clean output would pass just
 * as well if MySQL had never named it.
 *
 * Addresses are under reserved example domains, which can never route anywhere.
 *
 * Nothing here runs DDL or calls DB::purge(), which is what
 * {@see RollsBackLandlordRows} needs. The rolled-back transaction also undoes the
 * refused insert's auto-increment nothing — MySQL does not roll back
 * AUTO_INCREMENT, which is why no test here asserts a literal id.
 */

uses(RollsBackLandlordRows::class);

/**
 * One identity row, inserted with no model and no normalisation.
 */
function t2aExistingIdentity(string $address): int
{
    return (int) DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insertGetId([
        'email' => $address,
        'password' => null,
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Collect every message the application logs while the callback runs.
 *
 * `report()` goes to the log through the exception handler, so this is what
 * proves it was not called. Each entry carries the rendered message and the
 * context, including the `exception` the handler attaches.
 *
 * @return array{text: string, exceptions: list<Throwable>}
 */
function t2aLogged(Closure $run): array
{
    $text = [];
    $exceptions = [];

    Event::listen(static function (MessageLogged $logged) use (&$text, &$exceptions): void {
        $text[] = $logged->message;

        foreach ($logged->context as $value) {
            if ($value instanceof Throwable) {
                $exceptions[] = $value;

                for ($link = $value; $link !== null; $link = $link->getPrevious()) {
                    $text[] = $link->getMessage();
                }

                continue;
            }

            $text[] = is_scalar($value) ? (string) $value : json_encode($value);
        }
    });

    $run();

    return ['text' => implode("\n", $text), 'exceptions' => $exceptions];
}

it('really does get the address back from MySQL, which is why nothing renders it', function (): void {
    // The control for everything below. If this ever stops holding, the other
    // tests here would pass vacuously.
    $address = 'p2t2a-dup@example.invalid';

    t2aExistingIdentity($address);

    $caught = null;

    try {
        t2aExistingIdentity($address);
    } catch (QueryException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(QueryException::class)
        ->and($caught->getMessage())->toContain($address)
        ->and((string) $caught->getCode())->toBe('23000')
        // The number the writer reads, which is what tells a duplicate from a
        // foreign-key failure — both are SQLSTATE 23000.
        ->and(DriverDiagnosis::errorNumber($caught))->toBe(CreateIdentity::DUPLICATE_KEY);

    // And what OTS says instead: two codes, nothing from the row.
    $described = DriverDiagnosis::describe($caught);

    expect($described)->toBe('The driver reported SQLSTATE 23000, driver error 1062.')
        ->and($described)->not->toContain($address)
        ->and($described)->not->toContain('p2t2a-dup');
});

it('reports a duplicate by row id and never by address', function (): void {
    $address = 'p2t2a-dup@example.invalid';
    $existing = t2aExistingIdentity($address);

    $this->artisan('ots:create-identity', ['type' => AccountType::PracticeUser->value])
        ->expectsQuestion('Email address', $address)
        ->expectsOutputToContain('already exists, as identity ['.$existing.']')
        ->expectsOutputToContain('decision 0017')
        ->doesntExpectOutputToContain($address)
        ->doesntExpectOutputToContain('p2t2a-dup')
        ->doesntExpectOutputToContain('Duplicate entry')
        ->assertExitCode(CreateIdentityCommand::FAILURE);

    // Still one row, and it is the one that was there first.
    expect(DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)
        ->where('email', $address)->count())->toBe(1);
});

it('reports a duplicate that differs only in case by the same row id', function (): void {
    // The collation and the normalisation have to agree before the index is
    // reached: EmailAddress folds the typed address, and the column's named
    // utf8mb4_unicode_ci index folds the stored one.
    $existing = t2aExistingIdentity('p2t2a-dup@example.invalid');

    $this->artisan('ots:create-identity', ['type' => AccountType::Patient->value])
        ->expectsQuestion('Email address', 'P2T2A-Dup@Example.Invalid')
        ->expectsOutputToContain('already exists, as identity ['.$existing.']')
        ->doesntExpectOutputToContain('P2T2A-Dup')
        ->assertExitCode(CreateIdentityCommand::FAILURE);
});

it('lets no address reach a log line, an exception message or report()', function (): void {
    $address = 'p2t2a-dup@example.invalid';

    t2aExistingIdentity($address);

    $logged = t2aLogged(function () use ($address): void {
        $this->artisan('ots:create-identity', ['type' => AccountType::PracticeUser->value])
            ->expectsQuestion('Email address', $address)
            ->assertExitCode(CreateIdentityCommand::FAILURE);
    });

    expect($logged['text'])->not->toContain($address)
        ->and($logged['text'])->not->toContain('p2t2a-dup')
        ->and($logged['text'])->not->toContain('Duplicate entry');

    // report() is never called on a QueryException from identities. This is the
    // one place CreateIdentity departs from ChangeTenantState, which reports the
    // QueryException it caught: there the bindings are a tenant row and the
    // message is masked, here the driver's own reason is the secret.
    foreach ($logged['exceptions'] as $reported) {
        expect($reported)->not->toBeInstanceOf(QueryException::class);
    }
});

it('audits the refusal with no address and no subject', function (): void {
    $address = 'p2t2a-dup@example.invalid';
    $baseline = $this->landlordAuditBaseline;

    t2aExistingIdentity($address);

    $this->artisan('ots:create-identity', ['type' => AccountType::ThirdParty->value])
        ->expectsQuestion('Email address', $address)
        ->assertExitCode(CreateIdentityCommand::FAILURE);

    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    // All twelve columns AuditLog fills.
    expect($entry->occurred_at)->not->toBeNull()
        ->and($entry->action)->toBe(CreateIdentity::AUDIT_ACTION_REFUSED)
        ->and($entry->actor_type->value)->toBe('cli')
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->actor_label)->toBeString()
        ->and($entry->actor_label)->not->toBe('')
        ->and($entry->subject_type)->toBe(CreateIdentity::AUDIT_SUBJECT)
        // Nothing was written, so there is no record to point at.
        ->and($entry->subject_id)->toBeNull()
        ->and($entry->tenant_id)->toBeNull()
        ->and($entry->reason)->toBeNull()
        ->and($entry->ip)->toBeNull()
        ->and($entry->key_ref)->toBeNull()
        ->and($entry->context)->toBe([
            'account_type' => AccountType::ThirdParty->value,
            'refusal' => IdentityCreationRefusal::DuplicateEmail->value,
        ]);

    // Every column of the entry, decrypted, as one string.
    $written = $entry->getAttributes();

    foreach (['actor_label', 'reason', 'context', 'ip'] as $encrypted) {
        $written[$encrypted] = $entry->{$encrypted};
    }

    $serialised = json_encode($written);

    expect($serialised)->not->toContain($address)
        ->and($serialised)->not->toContain('p2t2a-dup')
        ->and($serialised)->not->toContain('example.invalid');
});

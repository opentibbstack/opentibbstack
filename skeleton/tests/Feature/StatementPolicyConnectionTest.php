<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Database\StatementGuard;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Database\StatementRule;
use OpenTibbStack\Core\Exceptions\StatementRefused;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/*
 * The statement policy on a real connection (task T-A1).
 *
 * StatementPolicyTest in the core package proves what the policy decides. This
 * file proves the decision is actually in the way: that it is attached to the
 * connection, that every path to the database goes through it — query builder,
 * Eloquent, a raw statement, an unprepared string, the schema builder — and
 * that the refusal arrives as itself rather than wrapped as a database error.
 *
 * It runs against a throwaway table rather than the audit log, which does not
 * exist yet: the audit table and its rule land in task T-A2. The probe table is
 * created before it is protected and dropped after it is unprotected, so no
 * bypass key is needed here.
 *
 * This is the application-layer half of AGENTS.md rule 20. The database-level
 * half, an application MySQL user with no UPDATE or DELETE grant on the audit
 * tables, is decision 0007's rule and arrives in Phases 3 and 4.
 */

function probeTable(): string
{
    return 'ots_statement_policy_probe';
}

function probeConnection(): string
{
    return LandlordMigrations::CONNECTION;
}

/**
 * An Eloquent model on the probe table, for the model write path.
 */
function probeModel(): Model
{
    return new class extends Model
    {
        protected $connection = 'landlord';

        protected $table = 'ots_statement_policy_probe';

        public $timestamps = false;

        protected $guarded = [];
    };
}

beforeEach(function (): void {
    // Created while the table is not protected yet, so the schema work needs
    // no bypass.
    Schema::connection(probeConnection())->dropIfExists(probeTable());

    Schema::connection(probeConnection())->create(probeTable(), function (Blueprint $table): void {
        $table->id();
        $table->string('note');
    });

    DB::connection(probeConnection())->table(probeTable())->insert(['note' => 'first']);

    app(StatementPolicy::class)->protect(StatementRule::appendOnly(probeTable()));
});

afterEach(function (): void {
    app(StatementPolicy::class)->reset();

    Schema::connection(probeConnection())->dropIfExists(probeTable());
});

it('lets a read and an append through', function (): void {
    DB::connection(probeConnection())->table(probeTable())->insert(['note' => 'second']);

    $notes = DB::connection(probeConnection())->table(probeTable())->orderBy('id')->pluck('note')->all();

    expect($notes)->toBe(['first', 'second']);
});

it('refuses every write path and leaves the row as it was', function (string $path): void {
    // The paths are named rather than handed in as closures, because a closure
    // in a dataset is a dataset provider to Pest, not a value.
    $write = match ($path) {
        'query builder update' => fn (): mixed => DB::connection(probeConnection())
            ->table(probeTable())->where('id', 1)->update(['note' => 'changed']),
        'query builder delete' => fn (): mixed => DB::connection(probeConnection())
            ->table(probeTable())->where('id', 1)->delete(),
        'query builder upsert' => fn (): mixed => DB::connection(probeConnection())
            ->table(probeTable())->upsert([['id' => 1, 'note' => 'changed']], ['id'], ['note']),
        'query builder locking read' => fn (): mixed => DB::connection(probeConnection())
            ->table(probeTable())->lockForUpdate()->get(),
        'model save' => function (): void {
            $row = probeModel()->newQuery()->findOrFail(1);
            $row->setAttribute('note', 'changed');
            $row->save();
        },
        'model delete' => function (): void {
            probeModel()->newQuery()->findOrFail(1)->delete();
        },
        'raw statement' => fn (): mixed => DB::connection(probeConnection())
            ->statement('truncate table `'.probeTable().'`'),
        'unprepared string' => fn (): mixed => DB::connection(probeConnection())
            ->unprepared('delete from `'.probeTable().'`'),
        'schema drop' => fn (): mixed => Schema::connection(probeConnection())->drop(probeTable()),
        'schema change' => fn (): mixed => Schema::connection(probeConnection())
            ->table(probeTable(), function (Blueprint $table): void {
                $table->string('extra')->nullable();
            }),
    };

    expect($write)->toThrow(StatementRefused::class);

    $connection = DB::connection(probeConnection());

    expect($connection->table(probeTable())->count())->toBe(1)
        ->and($connection->table(probeTable())->where('id', 1)->value('note'))->toBe('first');
})->with([
    'query builder update',
    'query builder delete',
    'query builder upsert',
    'query builder locking read',
    'model save',
    'model delete',
    'raw statement',
    'unprepared string',
    'schema drop',
    'schema change',
]);

it('lets a landlord migration do schema work on a protected table', function (): void {
    // The wiring task T-A2 depends on: the migration that creates the audit
    // table names it, and LandlordMigrations::using() is what carries the
    // purpose that permits the schema verbs. Proved here with a drop, which is
    // refused outside the purpose by the case above.
    $output = new OutputStyle(new ArrayInput([]), new NullOutput);

    LandlordMigrations::using(
        app(Migrator::class),
        $output,
        app(StatementPolicy::class),
        function (): void {
            Schema::connection(probeConnection())->drop(probeTable());
        },
    );

    expect(Schema::connection(probeConnection())->hasTable(probeTable()))->toBeFalse();
});

it('refuses a write to the protected table after the connection reconnects', function (): void {
    DB::connection(probeConnection())->reconnect();

    $update = fn (): mixed => DB::connection(probeConnection())
        ->table(probeTable())->where('id', 1)->update(['note' => 'changed']);

    expect($update)->toThrow(StatementRefused::class);
});

it('reaches the caller as a refusal, not as a database error', function (): void {
    // Laravel runs the beforeExecuting callbacks outside the try block that
    // turns a failure into a QueryException, so a refusal is not dressed up as
    // one. Application code catches StatementRefused.
    $refusal = null;

    try {
        DB::connection(probeConnection())->table(probeTable())->where('id', 1)->update(['note' => 'Dlamini']);
    } catch (Throwable $caught) {
        $refusal = $caught;
    }

    expect($refusal)->toBeInstanceOf(StatementRefused::class)
        ->and($refusal)->not->toBeInstanceOf(QueryException::class)
        ->and($refusal?->getMessage())->toContain(probeTable())
        ->and($refusal?->getMessage())->not->toContain('Dlamini')
        ->and($refusal?->getMessage())->not->toContain('note');
});

it('logs a refusal without logging the statement', function (): void {
    Log::spy();

    try {
        DB::connection(probeConnection())->table(probeTable())->where('id', 1)->update(['note' => 'Dlamini']);
    } catch (StatementRefused) {
        // The log entry is the subject, not the throw.
    }

    Log::shouldHaveReceived('warning')->once()->withArgs(
        function (string $message, array $context): bool {
            return $message === 'Statement refused by the OTS statement policy.'
                && $context === [
                    'connection' => probeConnection(),
                    'table' => probeTable(),
                    'verb' => 'UPDATE',
                ];
        },
    );
});

it('attaches to a connection that was resolved before the guard, and never twice', function (): void {
    $policy = app(StatementPolicy::class);
    $connection = DB::connection(probeConnection());

    // One guard is already in place: the service provider attached it while the
    // application booted. One read of the protected table, one full scan.
    $before = $policy->scans();
    $connection->table(probeTable())->count();

    expect($policy->scans() - $before)->toBe(1);

    // A second guard, sweeping the connections the manager has already
    // resolved. This is the path that covers a connection another provider
    // reached for during boot, whose ConnectionEstablished event has already
    // been and gone.
    $second = new StatementGuard($policy);
    $second->attachToResolved(app(DatabaseManager::class));

    // And asked to attach to the same connection again, which must do nothing:
    // otherwise a statement would be read, and a refusal logged, twice.
    $second->attach($connection);

    $before = $policy->scans();
    $connection->table(probeTable())->count();

    expect($policy->scans() - $before)->toBe(2);
});

it('reads a statement in full only when there is something in it to find', function (): void {
    $policy = app(StatementPolicy::class);
    $connection = DB::connection(probeConnection());

    $before = $policy->scans();

    $connection->select('select 1 as one');
    $connection->select('select ? as given', ['nothing to find here']);
    $connection->statement('set @probe = 1');

    expect($policy->scans() - $before)->toBe(0);

    $connection->table(probeTable())->count();

    expect($policy->scans() - $before)->toBe(1);
});

it('refuses two statements in one string at the driver as well as in the policy', function (): void {
    // Defence in depth for the policy's own separator rule: the connection
    // configuration turns PDO's multi-statement execution off, so a second
    // statement cannot travel in one string on any table, protected or not.
    $two = fn (): mixed => DB::connection(probeConnection())->unprepared('select 1; select 2');

    expect($two)->toThrow(QueryException::class);
});

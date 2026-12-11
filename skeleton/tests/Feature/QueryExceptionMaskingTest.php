<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Binding values stay out of exception messages (Phase 1 task T12b).
 *
 * Laravel substitutes a statement's bindings into the message of the
 * QueryException it throws unless the connection sets
 * `mask_bindings_in_exception_messages`. A failing write on a tenant connection
 * would therefore put the row it was writing into the message, and from there
 * into the log, the console and the chain of any exception thrown on top of it
 * (AGENTS.md rules 11 and 12).
 *
 * The setting is asserted on all three connections, and then proved on the one
 * this file can make fail without provisioning anything.
 *
 * ## What this does not claim
 *
 * The setting masks the bindings and nothing else. The host, the port and the
 * database name are appended by
 * `Illuminate\Database\QueryException::formatConnectionDetails()` whatever it is
 * set to, and the last test here pins that rather than implying otherwise: it
 * is why code that catches a QueryException must still not attach it to an
 * exception of its own, which is what DriverDiagnosis is for.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * A value that cannot be mistaken for anything else in a message.
 */
const MASKING_PROBE_VALUE = 'binding-value-that-must-not-appear';

/**
 * A query that fails in the driver, with one binding.
 *
 * A read on an unknown column: it reaches MySQL, so a real QueryException comes
 * back, and it changes nothing.
 */
function maskingFailure(): QueryException
{
    try {
        DB::connection(LandlordMigrations::CONNECTION)
            ->table('tenants')
            ->where('no_such_column', MASKING_PROBE_VALUE)
            ->get();
    } catch (QueryException $exception) {
        return $exception;
    }

    throw new RuntimeException('The probe query did not fail, so there is nothing to assert on.');
}

it('masks bindings on every connection OTS ships', function (string $connection): void {
    expect(config('database.connections.'.$connection.'.mask_bindings_in_exception_messages'))->toBeTrue();
})->with([
    'landlord' => LandlordMigrations::CONNECTION,
    'tenant' => TenantConnection::NAME,
    'provisioning' => ProvisioningConnection::NAME,
]);

it('reports a failing query without the value it was bound to', function (): void {
    $message = maskingFailure()->getMessage();

    expect($message)->not->toContain(MASKING_PROBE_VALUE)
        // The placeholder survives, so an operator still sees the shape of the
        // statement that failed.
        ->and($message)->toContain('?')
        // And the driver's own reason, which is what names the defect.
        ->and($message)->toContain('no_such_column');
});

it('keeps the bindings available to code that asks for them', function (): void {
    // Masking is about the message. The bindings are still on the exception for
    // code that handles the failure, which is where they may be read and where
    // they are not written to anything.
    expect(maskingFailure()->getBindings())->toContain(MASKING_PROBE_VALUE);
});

it('still names the database, which is why a query exception is never attached', function (): void {
    // Not a defect in the setting: the connection details are appended by
    // QueryException::formatConnectionDetails() whatever it says. This is the
    // reason SubdomainTenantFinder and CreateTenant attach DriverDiagnosis
    // instead of the exception they caught.
    $database = config('database.connections.'.LandlordMigrations::CONNECTION.'.database');

    expect($database)->toBeString()
        ->and(maskingFailure()->getMessage())->toContain((string) $database);
});

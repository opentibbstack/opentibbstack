<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Database\DriverDiagnosis;

/*
 * What a database failure is allowed to say about itself (Phase 1 task T12b).
 *
 * The exceptions are built by hand, as in MissingTableTest and for the same
 * reason: the cases that matter — a code that is not a SQLSTATE, an errorInfo
 * with nothing usable in it — are not ones MySQL produces on demand.
 *
 * SubdomainResolutionTest and CreateTenantFailureTest prove the two real paths
 * end to end.
 */

/**
 * A QueryException as the driver builds one: the SQLSTATE on the exception, the
 * driver's own error number in errorInfo, and a message full of the things that
 * must not travel.
 */
function diagnosisFailure(string|int $code, ?int $driverCode): QueryException
{
    $pdo = new class($code, $driverCode) extends PDOException
    {
        public function __construct(string|int $code, ?int $driverCode)
        {
            parent::__construct("Duplicate entry 'acme' for key 'tenants.tenants_subdomain_unique'");

            $this->code = $code;
            $this->errorInfo = $driverCode === null ? [(string) $code] : [(string) $code, $driverCode, 'no'];
        }
    };

    return new QueryException(
        'landlord',
        'insert into `tenants` (`name`, `subdomain`) values (?, ?)',
        ['Acme Practice', 'acme'],
        $pdo,
    );
}

it('reports the SQLSTATE and the driver error number, and nothing else', function (): void {
    expect(DriverDiagnosis::describe(diagnosisFailure('23000', 1062)))
        ->toBe('The driver reported SQLSTATE 23000, driver error 1062.');
});

it('says nothing from the statement, the bindings or the driver message', function (): void {
    $described = DriverDiagnosis::describe(diagnosisFailure('23000', 1062));

    expect($described)->not->toContain('Acme Practice')
        ->and($described)->not->toContain('acme')
        ->and($described)->not->toContain('insert into')
        ->and($described)->not->toContain('Duplicate entry')
        ->and($described)->not->toContain('landlord');
});

it('drops a code that is not a SQLSTATE', function (string|int $code): void {
    // A QueryException that wrapped something which is not a driver failure
    // carries whatever code that thing had. Five uppercase letters or digits is
    // the whole of the standard's shape; anything else is not repeated.
    expect(DriverDiagnosis::describe(diagnosisFailure($code, 1062)))
        ->toBe('The driver reported driver error 1062.');
})->with([
    'an integer zero, which is what a plain exception has' => [0],
    'too short' => ['2300'],
    'too long' => ['230000'],
    'lowercase' => ['hy000'],
    'a sentence' => ['something went wrong'],
    'the empty string' => [''],
    'a trailing newline on a real one' => ["23000\n"],
]);

it('reports the SQLSTATE alone when there is no error number', function (): void {
    expect(DriverDiagnosis::describe(diagnosisFailure('23000', null)))
        ->toBe('The driver reported SQLSTATE 23000.');
});

it('says so plainly when the failure carries neither', function (): void {
    expect(DriverDiagnosis::describe(new RuntimeException('something else entirely')))
        ->toBe(DriverDiagnosis::NOTHING);
});

it('hands back the driver error number on its own', function (): void {
    // Public since task T2a, which needs the number rather than the sentence:
    // `identities` carries a unique index and a foreign key, MySQL reports both
    // as SQLSTATE 23000, and the driver's own message for a duplicate names the
    // value that collided — which on that table is an email address. So 1062 has
    // to be told from 1452 on the number alone.
    expect(DriverDiagnosis::errorNumber(diagnosisFailure('23000', 1062)))->toBe(1062)
        ->and(DriverDiagnosis::errorNumber(diagnosisFailure('23000', 1452)))->toBe(1452);
});

it('has no driver error number to hand back when the failure is not a driver one', function (): void {
    expect(DriverDiagnosis::errorNumber(diagnosisFailure('23000', null)))->toBeNull()
        ->and(DriverDiagnosis::errorNumber(new RuntimeException('something else entirely')))->toBeNull();
});

it('hands back an exception that carries nothing underneath it', function (): void {
    $carrier = DriverDiagnosis::of(diagnosisFailure('23000', 1062));

    // Keeping the original as this one's previous would put back exactly what
    // the class exists to drop.
    expect($carrier)->toBeInstanceOf(RuntimeException::class)
        ->and($carrier->getPrevious())->toBeNull()
        ->and($carrier->getMessage())->toBe('The driver reported SQLSTATE 23000, driver error 1062.');
});

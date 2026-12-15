<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use PDOException;
use RuntimeException;
use Throwable;

/**
 * What a database failure may be told about itself: a SQLSTATE and a driver
 * error number, and nothing else (Phase 1 task T12b).
 *
 * A `QueryException` must never be attached to another exception. Laravel
 * substitutes the statement's bindings into its message unless the connection
 * sets `mask_bindings_in_exception_messages` — which `config/database.php` now
 * does on all three connections — and appends the host, the port and the
 * database name whatever that is set to, through
 * `Illuminate\Database\QueryException::formatConnectionDetails()`. So attaching
 * one puts connection details, and on an unmasked connection a row's values,
 * into the chain of whatever exception is thrown on top of it, and from there
 * into the log and the console (AGENTS.md rules 11 and 12).
 *
 * The driver's own message is no better. For the two failures OTS cares most
 * about it is built out of the values it is reporting on: a duplicate key names
 * the colliding value — a subdomain, on the one unique column an operator
 * controls — and a refused connection names the account and the host it was
 * refused for.
 *
 * What is left is what this class keeps, and both are codes rather than text:
 *
 *  - the **SQLSTATE**, accepted only as five uppercase letters or digits, which
 *    is the whole of the standard's shape. Anything else is not a SQLSTATE,
 *    whatever the exception says, and is dropped rather than repeated: a
 *    `QueryException` that wrapped something that is not a driver failure
 *    carries whatever code that thing had.
 *  - the **driver error number**, the integer at `errorInfo[1]`, which is what
 *    tells 1045 (access denied) from 2002 (cannot connect) from 1062
 *    (duplicate) once the SQLSTATE has said only `HY000` or `23000`.
 *
 * An operator diagnosing an outage needs that pair and can look it up. Nothing
 * in it came from a row, a credential or a configuration value.
 *
 * Internal (decision 0014 section 3).
 */
final class DriverDiagnosis
{
    /**
     * The shape of a SQLSTATE: five uppercase letters or digits, anchored at
     * both ends.
     */
    public const string SQLSTATE_PATTERN = '/\A[A-Z0-9]{5}\z/D';

    /**
     * What is said when the failure carries neither code.
     */
    public const string NOTHING = 'The driver reported no SQLSTATE and no error number.';

    private function __construct() {}

    /**
     * The failure as an exception safe to attach to another one.
     *
     * A fresh `RuntimeException` rather than the original with something
     * removed: an exception cannot have its message rewritten, and keeping the
     * original as *this* one's previous would put back exactly what this
     * exists to drop.
     */
    public static function of(Throwable $failure): RuntimeException
    {
        return new RuntimeException(self::describe($failure));
    }

    /**
     * The codes a database failure carries, as one sentence.
     */
    public static function describe(Throwable $failure): string
    {
        $parts = [];

        $sqlstate = (string) $failure->getCode();

        if (preg_match(self::SQLSTATE_PATTERN, $sqlstate) === 1) {
            $parts[] = 'SQLSTATE '.$sqlstate;
        }

        $number = self::errorNumber($failure);

        if ($number !== null) {
            $parts[] = 'driver error '.$number;
        }

        return $parts === []
            ? self::NOTHING
            : 'The driver reported '.implode(', ', $parts).'.';
    }

    /**
     * The driver's own error number, when there is one.
     *
     * `errorInfo` is PDO's three-element array: SQLSTATE, the driver's error
     * number, the driver's message. Only the middle element is read, and only
     * when it is an integer. `QueryException` copies the array off the
     * `PDOException` underneath, so this reads the same value from either.
     *
     * Public since task T2a, which needs the number itself rather than the
     * sentence. `identities` and `identity_tenant` each carry a unique index and
     * a foreign key, and MySQL reports both as SQLSTATE 23000 — so a caller that
     * has to tell a duplicate (1062) from a missing parent row (1452) cannot do
     * it on the SQLSTATE, and must not do it on the driver's message, which for
     * 1062 is built out of the value that collided. Reading `errorInfo` here
     * rather than in each caller keeps the one piece of PDO knowledge in the one
     * class that already has it.
     */
    public static function errorNumber(Throwable $failure): ?int
    {
        if (! $failure instanceof PDOException) {
            return null;
        }

        $info = $failure->errorInfo;

        $number = is_array($info) ? ($info[1] ?? null) : null;

        return is_int($number) ? $number : null;
    }
}

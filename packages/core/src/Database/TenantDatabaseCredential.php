<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use RuntimeException;
use SensitiveParameter;

/**
 * The password of a tenant's own MySQL account, on its way from being generated
 * to being stored and granted (Phase 1 deliverable 4, task T6).
 *
 * A type rather than a bare string, for two reasons that are both about where a
 * credential must not go (AGENTS.md rules 11 and 12):
 *
 *  - it has no `__toString()`, so it cannot be interpolated into a message, a
 *    log line or a URL by accident. Reading the value is a call to `reveal()`,
 *    which is greppable and which a reviewer can count;
 *  - it is generated in one place, so there is no second opinion about how many
 *    bytes of randomness a tenant login gets.
 *
 * ## Why hexadecimal
 *
 * `CREATE USER ... IDENTIFIED BY` takes a literal: MySQL does not accept a
 * placeholder there, so this one value reaches the server inside the statement
 * text rather than as a bound parameter. A hexadecimal alphabet means the
 * plaintext cannot contain a quote, a backslash or anything else that is syntax
 * — the statement is safe by construction and not by escaping. 32 bytes of
 * `random_bytes()` is 256 bits of entropy, which is far more than the 64 hex
 * characters cost in storage.
 *
 * `random_bytes()` is the CSPRNG; `rand()`, `mt_rand()` and `uniqid()` are
 * banned by the static analysis, and this calls no cryptographic primitive
 * itself, so AGENTS.md rule 14 is untouched.
 *
 * Internal (decision 0014 section 3). The stored form is the business of
 * `OpenTibbStack\Core\Casts\TenantDatabasePassword`, which is the only code that
 * writes or reads the column.
 */
final readonly class TenantDatabaseCredential
{
    /**
     * Bytes of randomness behind one tenant password.
     */
    public const int BYTES = 32;

    /**
     * The shape the generated value always has, and which the provisioner
     * re-checks before putting it into a statement.
     */
    public const string PATTERN = '/\A[0-9a-f]{64}\z/D';

    private function __construct(
        #[SensitiveParameter]
        private string $value,
    ) {}

    public static function generate(): self
    {
        return new self(bin2hex(random_bytes(self::BYTES)));
    }

    /**
     * The plaintext password.
     *
     * Deliberately named for what calling it does. Every call site is one that
     * has to be looked at: storing it through the encrypted cast, and building
     * the one statement that creates the MySQL account.
     */
    public function reveal(): string
    {
        return $this->value;
    }

    /**
     * Refuse a value that is not the shape this class guarantees.
     *
     * Belt and braces in front of the one statement that carries the plaintext
     * as a literal. It can only fire if this class is changed, which is exactly
     * when it should.
     *
     * @throws RuntimeException
     */
    public function assertSafeToInterpolate(): void
    {
        if (preg_match(self::PATTERN, $this->value) !== 1) {
            // The value is not in the message (rule 12). Its length is enough
            // to tell a developer what went wrong.
            throw new RuntimeException(sprintf(
                'A generated tenant database password must be 64 hexadecimal characters; this one is %d '
                .'characters and does not match. It would be interpolated into a CREATE USER statement, which '
                .'is only safe because the alphabet holds no syntax.',
                strlen($this->value),
            ));
        }
    }
}

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use RuntimeException;

/**
 * What a tenant's database and MySQL account are called (Phase 1 deliverable 4,
 * task T6).
 *
 * One tenant, one database, one account, both named `ots_t_<id>` from the
 * tenant's own primary key. Identical by construction, so either can be derived
 * from the other and neither has to be looked up to be recognised.
 *
 * ## The id is not known before the insert
 *
 * `tenants.database` and `tenants.db_username` are `NOT NULL UNIQUE`, and the id
 * that names them does not exist until the row is inserted. So the creation
 * action inserts the row with a `placeholder()` in each column and updates both
 * to the real names in the **same landlord transaction**. Nothing outside that
 * transaction ever sees a placeholder, and the unique indexes stay satisfied the
 * whole way through. A placeholder is random rather than derived, so two
 * creations racing each other cannot collide on it.
 *
 * ## The pattern is tighter than the one the connection enforces
 *
 * `TenantConnection` accepts any word-character identifier within MySQL's
 * length limits, and records that T6 owns the convention and may tighten it.
 * This is that tightening, and it is applied here rather than there: the
 * connection has to keep accepting the names of tenants that already exist,
 * including the test harness's own, while this class governs what a *new* tenant
 * is called. `TenantConnection` is released code and is not edited (AGENTS.md
 * rule 23 in spirit, and decision 0014 on frozen surface).
 *
 * ## The testing suffix
 *
 * No application code can drop a tenant database: `DROP DATABASE` is refused on
 * every guarded connection under every bypass purpose but one, the test
 * harness's teardown of a throwaway database, which is authorised by this very
 * suffix (task T-A1, task T9b). The suite's guards all recognise a throwaway
 * database by the `_testing` suffix, and so does that teardown. So in the
 * **testing environment only**, `ots.tenant_database_suffix` is appended to both
 * names and must end in `_testing`. In every other environment the configured
 * value is ignored entirely and the shape is exactly `ots_t_<id>`, whatever the
 * environment variable says.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class TenantNames
{
    /**
     * The prefix both names share.
     */
    public const string PREFIX = 'ots_t_';

    /**
     * The prefix of the placeholder written during the insert.
     */
    public const string PLACEHOLDER_PREFIX = 'ots_pending_';

    /**
     * Bytes of randomness in a placeholder. Sixteen hex characters on top of the
     * twelve-character prefix is 28, inside MySQL's 32-character account limit.
     */
    private const int PLACEHOLDER_BYTES = 8;

    /**
     * The configuration key holding the testing suffix, and the environment
     * variable behind it.
     */
    public const string SUFFIX_CONFIG_KEY = 'ots.tenant_database_suffix';

    public const string SUFFIX_ENV_KEY = 'OTS_TENANT_DATABASE_SUFFIX';

    /**
     * The environments in which a suffix is honoured at all.
     *
     * @var list<string>
     */
    private const array SUFFIXED_ENVIRONMENTS = ['testing'];

    /**
     * MySQL's own limits: 64 characters for a database identifier, 32 for an
     * account name. The account name is what binds in practice.
     */
    public const int MAX_DATABASE_LENGTH = 64;

    public const int MAX_ACCOUNT_LENGTH = 32;

    private function __construct(
        /**
         * The suffix appended to both names. Empty outside the testing
         * environment.
         */
        public string $suffix,
    ) {}

    /**
     * Read the convention for one environment.
     *
     * @param  string  $environment  The application environment.
     * @param  mixed  $suffix  Whatever configuration holds for
     *                         {@see self::SUFFIX_CONFIG_KEY}, including null.
     *
     * @throws RuntimeException when a suffix is configured for the testing
     *                          environment and is not usable.
     */
    public static function forEnvironment(string $environment, mixed $suffix): self
    {
        if (! in_array($environment, self::SUFFIXED_ENVIRONMENTS, true)) {
            // Deliberately not an error. A developer who exports the variable
            // in a shell and then runs the command against a real platform
            // must get production names, not a refusal and not a suffixed
            // database.
            return new self('');
        }

        if ($suffix === null || $suffix === '') {
            return new self('');
        }

        if (! is_string($suffix) || preg_match('/\A_[a-z0-9_]{1,16}\z/D', $suffix) !== 1) {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], must be a short lowercase suffix '
                .'beginning with an underscore, such as [_testing].',
                self::SUFFIX_CONFIG_KEY,
                self::SUFFIX_ENV_KEY,
            ));
        }

        if (! str_ends_with($suffix, '_testing')) {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], must end in [_testing]. Nothing can drop '
                .'a tenant database (task T-A1), so a database a test created has to be recognisable as '
                .'throwaway by every guard in the suite.',
                self::SUFFIX_CONFIG_KEY,
                self::SUFFIX_ENV_KEY,
            ));
        }

        return new self($suffix);
    }

    /**
     * The database name for a tenant id.
     *
     * @throws RuntimeException when the id is not a positive integer, or the
     *                          name would not fit.
     */
    public function database(int $id): string
    {
        return $this->nameFor($id, self::MAX_DATABASE_LENGTH, 'database name');
    }

    /**
     * The MySQL account name for a tenant id. The same string as the database
     * name, subject to the shorter limit.
     *
     * @throws RuntimeException when the id is not a positive integer, or the
     *                          name would not fit.
     */
    public function account(int $id): string
    {
        return $this->nameFor($id, self::MAX_ACCOUNT_LENGTH, 'account name');
    }

    /**
     * The pattern a name built by this class matches, for the environment it was
     * built for.
     *
     * Published as a pattern rather than only as a check so that the provisioner
     * can refuse an identifier it was handed by anything other than this class.
     */
    public function pattern(): string
    {
        return '/\A'.preg_quote(self::PREFIX, '/').'[1-9][0-9]*'.preg_quote($this->suffix, '/').'\z/D';
    }

    /**
     * Whether a name is one this class would have produced.
     */
    public function matches(string $name): bool
    {
        return preg_match($this->pattern(), $name) === 1;
    }

    /**
     * A unique stand-in for the two name columns, used only between the insert
     * and the update inside one landlord transaction.
     *
     * `random_bytes()` rather than anything time-based or sequential: two
     * creations running at the same moment must not produce the same
     * placeholder, because both name columns are unique and the loser would
     * fail for a reason that has nothing to do with it.
     */
    public static function placeholder(): string
    {
        return self::PLACEHOLDER_PREFIX.bin2hex(random_bytes(self::PLACEHOLDER_BYTES));
    }

    /**
     * Normalise an operator's subdomain: trim it and lowercase it.
     *
     * This is the one place normalisation happens, so the value the creation
     * action checks and stores is the same value the command showed back.
     * `ChecksSubdomain` never alters its input and never repairs a candidate,
     * which is why this exists at all — see that contract's docblock.
     */
    public static function normaliseSubdomain(string $subdomain): string
    {
        return strtolower(trim($subdomain));
    }

    private function nameFor(int $id, int $maxLength, string $what): string
    {
        if ($id < 1) {
            throw new RuntimeException(sprintf(
                'A tenant %s is built from the tenant id, which is a positive integer; [%d] is not.',
                $what,
                $id,
            ));
        }

        $name = self::PREFIX.$id.$this->suffix;

        if (strlen($name) > $maxLength) {
            throw new RuntimeException(sprintf(
                'The tenant %s for tenant [%d] would be %d characters, and MySQL allows %d.',
                $what,
                $id,
                strlen($name),
                $maxLength,
            ));
        }

        return $name;
    }
}

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use InvalidArgumentException;
use JsonException;

/**
 * The extra detail on an audit entry, validated before it is stored (task
 * T-A2).
 *
 * An audit context answers "what exactly happened": which state a tenant moved
 * to, how many migrations ran, which export format was asked for. It is stored
 * encrypted (`EncryptedJson`), so this class is not what keeps it out of the
 * wrong hands. What it keeps out is the kind of value that should not be in an
 * audit entry at all:
 *
 *  - **Only scalars, nulls and arrays of them.** An object is refused rather
 *    than serialised. Handing a model to the audit log is the shortest route to
 *    writing every decrypted attribute of a patient record into a context bag
 *    (AGENTS.md rule 11), and a closure or a resource cannot be stored at all.
 *  - **A depth cap.** Three levels is enough to describe an action; deeper
 *    usually means a whole record went in by accident.
 *  - **A size cap.** 4 KB of ciphertext per entry keeps the audit table's
 *    growth predictable (decision 0007 already warns it grows quickly). The cap
 *    is measured on the encoded document, before encryption, because that is
 *    the part a caller controls.
 *  - **Denied keys.** A context carrying a key called `password`, `secret`,
 *    `token`, `db_password` or `key` is refused, at any depth. Keys never go in
 *    the database, the repo, logs or error output (AGENTS.md rule 12), and an
 *    audit entry is all four at once. Matching is on whole words inside the key
 *    name, so `api_token` and `apiToken` are refused and `monkey` is not.
 *
 * Every refusal names the key path and the type. Never the value: a message
 * explaining that a context was refused for holding a secret must not quote the
 * secret.
 */
final readonly class AuditContext
{
    /**
     * Levels of nesting allowed, counting the context itself as the first.
     */
    public const int MAX_DEPTH = 3;

    /**
     * Bytes of JSON allowed, measured before encryption.
     */
    public const int MAX_BYTES = 4096;

    /**
     * Words that may not appear in a key at any depth.
     *
     * @var list<string>
     */
    private const array DENIED_WORDS = ['password', 'secret', 'token', 'key'];

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function __construct(public array $value) {}

    /**
     * @param  array<array-key, mixed>  $context
     */
    public static function of(array $context): self
    {
        self::walk($context, depth: 1, path: '');

        try {
            $encoded = json_encode($context, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // Reached only by something the walk above cannot see, such as a
            // string that is not valid UTF-8. The values are not in the
            // message.
            throw new InvalidArgumentException(
                'An audit context must be encodable as JSON.',
                previous: $exception,
            );
        }

        if (strlen($encoded) > self::MAX_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'An audit context is at most %d bytes of JSON; this one is %d. Record what happened, not the '
                .'records it happened to.',
                self::MAX_BYTES,
                strlen($encoded),
            ));
        }

        return new self($context);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->value;
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    private static function walk(array $context, int $depth, string $path): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException(sprintf(
                'An audit context nests at most %d levels deep; [%s] is deeper.',
                self::MAX_DEPTH,
                $path,
            ));
        }

        foreach ($context as $key => $value) {
            $here = $path === '' ? (string) $key : $path.'.'.$key;

            if (is_string($key)) {
                self::guardKey($key, $here);
            }

            if (is_array($value)) {
                self::walk($value, $depth + 1, $here);

                continue;
            }

            if ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException(sprintf(
                    'An audit context holds scalars, nulls and arrays of them. [%s] holds a %s.',
                    $here,
                    get_debug_type($value),
                ));
            }
        }
    }

    private static function guardKey(string $key, string $path): void
    {
        foreach (self::words($key) as $word) {
            if (in_array($word, self::DENIED_WORDS, true)) {
                throw new InvalidArgumentException(sprintf(
                    'An audit context may not hold [%s]: the word [%s] in the key says this is a credential, '
                    .'and credentials never reach the audit log (AGENTS.md rule 12).',
                    $path,
                    $word,
                ));
            }
        }
    }

    /**
     * The words in a key name: `db_password`, `api-token` and `apiToken` all
     * come apart into their parts, lowercased.
     *
     * @return list<string>
     */
    private static function words(string $key): array
    {
        $parts = preg_split('/(?<=[a-z0-9])(?=[A-Z])|[^A-Za-z0-9]+/', $key);

        if ($parts === false) {
            // An unsplittable key is treated as one word rather than waved
            // through.
            return [mb_strtolower($key)];
        }

        return array_values(array_filter(array_map(
            static fn (string $part): string => mb_strtolower($part),
            $parts,
        ), static fn (string $part): bool => $part !== ''));
    }
}

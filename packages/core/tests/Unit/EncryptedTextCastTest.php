<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\Crypt;
use OpenTibbStack\Core\Casts\EncryptedText;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\TestCase;

/*
 * The encrypted-text cast on its own, with no database (task T-A2).
 *
 * The round trip through a saved row is proved in
 * skeleton/tests/Feature/AuditLogTest.php. What is proved here is the behaviour
 * at the edges: an unreadable value fails closed, a key reference this version
 * cannot resolve is refused rather than guessed at, and no failure message
 * carries the value or the ciphertext (AGENTS.md rules 11 and 12).
 */

uses(TestCase::class);

const TEXT_PLAINTEXT = 'DOMAIN\\practice.admin';

function textCast(): EncryptedText
{
    return new EncryptedText;
}

function entry(?int $id = null): AuditEntry
{
    $entry = new AuditEntry;

    if ($id !== null) {
        $entry->forceFill(['id' => $id]);
    }

    return $entry;
}

it('encrypts on the way in and decrypts on the way out', function (): void {
    $stored = textCast()->set(entry(), 'actor_label', TEXT_PLAINTEXT, []);

    expect($stored)->toHaveKey('actor_label');

    $ciphertext = $stored['actor_label'];

    expect($ciphertext)->toBeString()
        ->and($ciphertext)->not->toContain(TEXT_PLAINTEXT)
        ->and(textCast()->get(entry(), 'actor_label', $ciphertext, []))->toBe(TEXT_PLAINTEXT);
});

it('produces different ciphertext every time', function (): void {
    // A shared IV would make the column leak equality: two entries written by
    // the same operator would be visibly the same operator.
    $first = textCast()->set(entry(), 'actor_label', TEXT_PLAINTEXT, [])['actor_label'];
    $second = textCast()->set(entry(), 'actor_label', TEXT_PLAINTEXT, [])['actor_label'];

    expect($first)->not->toBe($second);
});

it('passes null through in both directions', function (): void {
    expect(textCast()->set(entry(), 'ip', null, []))->toBe(['ip' => null])
        ->and(textCast()->get(entry(), 'ip', null, []))->toBeNull()
        ->and(textCast()->get(entry(), 'ip', '', []))->toBeNull();
});

it('stores an empty string as an encrypted empty string', function (): void {
    // Unlike the tenant password cast, an empty value here is not a security
    // problem, so it round trips rather than being refused.
    $stored = textCast()->set(entry(), 'reason', '', []);

    expect($stored['reason'])->toBeString()
        ->and($stored['reason'])->not->toBe('')
        ->and(textCast()->get(entry(), 'reason', $stored['reason'], []))->toBe('');
});

it('refuses a stored value that is not a string', function (mixed $value): void {
    expect(fn () => textCast()->get(entry(7), 'reason', $value, []))
        ->toThrow(RuntimeException::class);
})->with([[123], [['array']], [true]]);

it('fails closed when the stored value cannot be decrypted', function (): void {
    expect(fn () => textCast()->get(entry(7), 'reason', 'not-a-payload', []))
        ->toThrow(RuntimeException::class);
});

it('refuses a key reference it cannot resolve, in both directions', function (string $method): void {
    // Decision 0016: a row written under the Phase 3 platform key is read under
    // that key or not at all. There is no fallback to APP_KEY, because a
    // fallback either fails with a confusing message or succeeds against a row
    // that was meant for another key and hides a key-management bug.
    $attributes = ['key_ref' => 'platform-v1'];

    $call = $method === 'get'
        ? fn () => textCast()->get(entry(7), 'reason', 'anything', $attributes)
        : fn () => textCast()->set(entry(7), 'reason', 'anything', $attributes);

    expect($call)->toThrow(RuntimeException::class);
})->with(['get', 'set']);

it('names the key reference and the row, and nothing else, when it refuses one', function (): void {
    try {
        textCast()->get(entry(7), 'reason', 'anything', ['key_ref' => 'platform-v1']);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('platform-v1')
            ->and($exception->getMessage())->toContain('[7]')
            ->and($exception->getMessage())->toContain('reason')
            ->and($exception->getMessage())->not->toContain('anything');

        return;
    }

    // Reached only if nothing was thrown.
    expect(false)->toBeTrue();
});

it('treats a missing key reference as the application key', function (): void {
    // A partial select that does not fetch key_ref must not throw. In Phase 3
    // such a read fails inside the encrypter instead, which is the safe
    // direction: a payload wrapped under another key does not decrypt.
    $ciphertext = textCast()->set(entry(), 'ip', '198.51.100.7', [])['ip'];

    expect(textCast()->get(entry(), 'ip', $ciphertext, []))->toBe('198.51.100.7');
});

it('puts neither the value nor the ciphertext in a failure message', function (): void {
    $ciphertext = Crypt::encryptString(TEXT_PLAINTEXT);
    $corrupted = strrev($ciphertext);

    try {
        textCast()->get(entry(7), 'actor_label', $corrupted, []);
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();

        expect($message)->not->toContain(TEXT_PLAINTEXT)
            ->and($message)->not->toContain($corrupted)
            ->and($message)->not->toContain($ciphertext)
            ->and($message)->toContain('actor_label')
            ->and($message)->toContain('[7]');

        return;
    }

    expect(false)->toBeTrue();
});

it('names an unsaved row as unsaved rather than guessing', function (): void {
    try {
        textCast()->get(entry(), 'reason', 'not-a-payload', []);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('unsaved');

        return;
    }

    expect(false)->toBeTrue();
});

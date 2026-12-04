<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\Crypt;
use OpenTibbStack\Core\Casts\EncryptedJson;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\TestCase;

/*
 * The encrypted-JSON cast on its own, with no database (task T-A2).
 *
 * It serialises and then hands the string to the encrypted-text cast, so the
 * key rules are that cast's rules and are proved in EncryptedTextCastTest. What
 * is proved here is the JSON half: the document survives a round trip, and
 * anything that is not a JSON document fails loudly instead of being stored as
 * something else.
 */

uses(TestCase::class);

function jsonCast(): EncryptedJson
{
    return new EncryptedJson;
}

function jsonEntry(?int $id = null): AuditEntry
{
    $model = new AuditEntry;

    if ($id !== null) {
        $model->forceFill(['id' => $id]);
    }

    return $model;
}

it('encrypts and decodes a document unchanged', function (): void {
    $context = ['migrations' => 3, 'step' => false, 'names' => ['one', 'two'], 'note' => null];

    $stored = jsonCast()->set(jsonEntry(), 'context', $context, []);

    expect($stored['context'])->toBeString()
        ->and($stored['context'])->not->toContain('migrations')
        ->and(jsonCast()->get(jsonEntry(), 'context', $stored['context'], []))->toBe($context);
});

it('stores an empty context as an empty document, not as null', function (): void {
    $stored = jsonCast()->set(jsonEntry(), 'context', [], []);

    expect($stored['context'])->toBeString()
        ->and(jsonCast()->get(jsonEntry(), 'context', $stored['context'], []))->toBe([]);
});

it('passes null through in both directions', function (): void {
    expect(jsonCast()->set(jsonEntry(), 'context', null, []))->toBe(['context' => null])
        ->and(jsonCast()->get(jsonEntry(), 'context', null, []))->toBeNull()
        ->and(jsonCast()->get(jsonEntry(), 'context', '', []))->toBeNull();
});

it('keeps unicode and slashes readable in the stored document', function (): void {
    // Not cosmetic: an escaped document is larger, and the size cap in
    // AuditContext is measured on the encoded form.
    $context = ['path' => 'tenants/demo', 'name' => 'Grüße'];

    $stored = jsonCast()->set(jsonEntry(), 'context', $context, []);

    $decrypted = Crypt::decryptString((string) $stored['context']);

    expect($decrypted)->toBe('{"path":"tenants/demo","name":"Grüße"}')
        ->and(jsonCast()->get(jsonEntry(), 'context', $stored['context'], []))->toBe($context);
});

it('refuses on the way out what was never a document on the way in', function (mixed $value): void {
    // There is no type guard on the write side: the cast's generic is what
    // keeps a non-array out, and static analysis enforces it. Anything that
    // slips past is refused here, where the model's promise of an array is
    // kept.
    $stored = jsonCast()->set(jsonEntry(7), 'context', $value, []);

    expect(fn () => jsonCast()->get(jsonEntry(7), 'context', $stored['context'], []))
        ->toThrow(RuntimeException::class);
})->with([['a string'], [123], [true]]);

it('refuses a stored value that decrypts to something that is not JSON', function (): void {
    $ciphertext = Crypt::encryptString('not json at all');

    expect(fn () => jsonCast()->get(jsonEntry(7), 'context', $ciphertext, []))
        ->toThrow(RuntimeException::class);
});

it('refuses a stored value that decrypts to a JSON scalar', function (): void {
    // `"text"` is valid JSON and is not a document. Returning it would hand a
    // caller a string where the model promises an array.
    $ciphertext = Crypt::encryptString('"text"');

    expect(fn () => jsonCast()->get(jsonEntry(7), 'context', $ciphertext, []))
        ->toThrow(RuntimeException::class);
});

it('puts the decrypted document in no failure message', function (): void {
    $ciphertext = Crypt::encryptString('{"secret-note": "not json, missing brace"');

    try {
        jsonCast()->get(jsonEntry(7), 'context', $ciphertext, []);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('secret-note')
            ->and($exception->getMessage())->toContain('context')
            ->and($exception->getMessage())->toContain('[7]');

        return;
    }

    // Reached only if nothing was thrown.
    expect(false)->toBeTrue();
});

it('refuses a key reference it cannot resolve', function (): void {
    expect(fn () => jsonCast()->set(jsonEntry(7), 'context', ['a' => 1], ['key_ref' => 'platform-v1']))
        ->toThrow(RuntimeException::class);
});

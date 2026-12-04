<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Audit\AuditContext;

/*
 * What may go into an audit entry's context (task T-A2).
 *
 * The context is stored encrypted, so this class is not what keeps it from the
 * wrong eyes. It is what keeps the wrong thing out of the audit log in the
 * first place: an object that would drag a whole record in with it, a bag deep
 * enough to be a record rather than a description, a document large enough to
 * matter to a table decision 0007 already warns grows quickly, and a key whose
 * name says it holds a credential (AGENTS.md rules 11 and 12).
 */

it('keeps a flat bag of scalars unchanged', function (): void {
    $context = ['migrations' => 3, 'step' => false, 'ratio' => 1.5, 'note' => null, 'from' => 'active'];

    expect(AuditContext::of($context)->toArray())->toBe($context);
});

it('keeps an empty context', function (): void {
    expect(AuditContext::of([])->toArray())->toBe([]);
});

it('allows nesting up to the cap', function (): void {
    $context = ['one' => ['two' => ['three' => 'deep enough']]];

    expect(AuditContext::of($context)->toArray())->toBe($context);
});

it('refuses nesting past the cap', function (): void {
    expect(fn () => AuditContext::of(['one' => ['two' => ['three' => ['four' => 'too deep']]]]))
        ->toThrow(InvalidArgumentException::class);
});

it('names the path, not the value, when it refuses for depth', function (): void {
    try {
        AuditContext::of(['one' => ['two' => ['three' => ['four' => 'a patient note']]]]);
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toContain('one.two.three')
            ->and($exception->getMessage())->not->toContain('a patient note');

        return;
    }

    expect(false)->toBeTrue();
});

it('refuses anything that is not a scalar, a null or an array', function (mixed $value): void {
    expect(fn () => AuditContext::of(['subject' => $value]))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'an object' => [new stdClass],
    // Wrapped in a list, because a bare closure in a dataset is a value Pest
    // calls rather than a value it passes.
    'a closure' => [[static fn (): string => 'no']],
    'a resource' => [STDERR],
]);

it('names the path and the type, not the value, when it refuses a type', function (): void {
    $object = new stdClass;
    $object->note = 'a patient note';

    try {
        AuditContext::of(['nested' => ['subject' => $object]]);
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toContain('nested.subject')
            ->and($exception->getMessage())->toContain('stdClass')
            ->and($exception->getMessage())->not->toContain('a patient note');

        return;
    }

    expect(false)->toBeTrue();
});

it('refuses a context larger than the size cap', function (): void {
    $context = ['note' => str_repeat('a', AuditContext::MAX_BYTES)];

    expect(fn () => AuditContext::of($context))
        ->toThrow(InvalidArgumentException::class);
});

it('allows a context just inside the size cap', function (): void {
    // {"note":"…"} is 11 characters of structure around the value.
    $context = ['note' => str_repeat('a', AuditContext::MAX_BYTES - 11)];

    expect(AuditContext::of($context)->toArray())->toBe($context);
});

it('refuses a key that says it holds a credential', function (string $key): void {
    expect(fn () => AuditContext::of([$key => 'whatever']))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'password',
    'PASSWORD',
    'secret',
    'token',
    'key',
    'db_password',
    'api_token',
    'apiToken',
    'api-key',
    'client.secret',
]);

it('refuses a denied key at any depth', function (): void {
    expect(fn () => AuditContext::of(['tenant' => ['database' => ['db_password' => 'whatever']]]))
        ->toThrow(InvalidArgumentException::class);
});

it('names the key and the word, not the value, when it refuses a key', function (): void {
    try {
        AuditContext::of(['db_password' => 'hunter2']);
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toContain('db_password')
            ->and($exception->getMessage())->toContain('password')
            ->and($exception->getMessage())->not->toContain('hunter2');

        return;
    }

    expect(false)->toBeTrue();
});

it('allows a key that merely contains a denied word inside another word', function (string $key): void {
    // Whole words, not substrings: a context that cannot say `monkey` or
    // `keyboard` would be refused for no reason, and a developer who has to
    // rename an innocent key learns to work around the validator.
    expect(AuditContext::of([$key => 'fine'])->toArray())->toBe([$key => 'fine']);
})->with(['monkey', 'keyboard', 'tokenised_elsewhere_no', 'passwordless_no']);

it('allows a list with numeric keys', function (): void {
    $context = ['states' => ['active', 'read-only']];

    expect(AuditContext::of($context)->toArray())->toBe($context);
});

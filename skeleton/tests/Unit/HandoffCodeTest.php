<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\HandoffCode;

/*
 * What a handoff token and a browser handle are made of (Phase 2 deliverable 3,
 * decision 0024 section 1, task T10).
 *
 * A unit test with no application: the class reaches `random_bytes()` and
 * nothing else, which is the property worth having — a token's shape cannot
 * depend on configuration, on a connection or on which host asked.
 */

it('mints a token of the agreed length and alphabet', function (): void {
    $code = HandoffCode::fresh();

    expect(strlen($code->value()))->toBe(HandoffCode::LENGTH)
        ->and(strlen($code->selector))->toBe(HandoffCode::SELECTOR_LENGTH)
        ->and(strlen($code->verifier))->toBe(HandoffCode::VERIFIER_LENGTH)
        ->and(strspn($code->value(), HandoffCode::ALPHABET))->toBe(HandoffCode::LENGTH)
        ->and($code->isWellFormed())->toBeTrue();
});

it('mints a different token every time', function (): void {
    // Not a statistical claim: 240 bits twice the same would be a broken
    // generator, and this is the assertion that would catch a constant.
    $first = HandoffCode::fresh()->value();
    $second = HandoffCode::fresh()->value();

    expect($first)->not->toBe($second);
});

it('splits a submitted token into the halves the row is keyed by', function (): void {
    $code = HandoffCode::fresh();

    $submitted = HandoffCode::submitted($code->value());

    expect($submitted->selector)->toBe($code->selector)
        ->and($submitted->verifier)->toBe($code->verifier);
});

it('accepts a token that has picked up stray spacing or case', function (): void {
    // A token crosses a form, and a careless template is a likelier source of a
    // stray space than a careless person.
    $code = HandoffCode::fresh();

    $mangled = ' '.strtoupper($code->value()).' ';

    expect(HandoffCode::submitted($mangled)->value())->toBe($code->value());
});

it('reads anything that is not a token as two empty strings', function (string $value): void {
    // Both empty rather than a placeholder, so the caller's single hash
    // comparison still runs and cannot accidentally match.
    $submitted = HandoffCode::submitted($value);

    expect($submitted->selector)->toBe('')
        ->and($submitted->verifier)->toBe('')
        ->and($submitted->isWellFormed())->toBeFalse();
})->with([
    'empty' => [''],
    'one character short' => [str_repeat('a', HandoffCode::LENGTH - 1)],
    'one character long' => [str_repeat('a', HandoffCode::LENGTH + 1)],
    'outside the alphabet' => [str_repeat('a', HandoffCode::LENGTH - 1).'z'],
    // Base32 letters that are not hex digits, so that folding case cannot
    // accidentally turn them into one.
    'base32 but not hex' => [str_repeat('Z', HandoffCode::LENGTH)],
    'a null byte' => [str_repeat('a', HandoffCode::LENGTH - 1)."\0"],
]);

it('mints a handle of the agreed length and alphabet', function (): void {
    $handle = HandoffCode::freshHandle();

    expect(strlen($handle))->toBe(HandoffCode::HANDLE_LENGTH)
        ->and(strspn($handle, HandoffCode::ALPHABET))->toBe(HandoffCode::HANDLE_LENGTH)
        ->and(HandoffCode::isHandle($handle))->toBeTrue();
});

it('mints a different handle every time', function (): void {
    expect(HandoffCode::freshHandle())->not->toBe(HandoffCode::freshHandle());
});

it('refuses anything that is not a handle, without repairing it', function (string $value): void {
    // Nothing is stripped and nothing is folded: a handle is passed from one
    // server to another through a query string and is never typed, so a value
    // that is not already in the one form it is written in is not a handle.
    expect(HandoffCode::isHandle($value))->toBeFalse();
})->with([
    'empty' => [''],
    'one short' => [str_repeat('a', HandoffCode::HANDLE_LENGTH - 1)],
    'one long' => [str_repeat('a', HandoffCode::HANDLE_LENGTH + 1)],
    'upper case' => [str_repeat('A', HandoffCode::HANDLE_LENGTH)],
    'with a space' => [' '.str_repeat('a', HandoffCode::HANDLE_LENGTH - 1)],
    'outside the alphabet' => [str_repeat('a', HandoffCode::HANDLE_LENGTH - 1).'g'],
    'a token' => [str_repeat('a', HandoffCode::LENGTH)],
]);

it('keeps a handle and a token different lengths', function (): void {
    // So that neither can be submitted where the other is expected and pass the
    // shape check on the way through.
    expect(HandoffCode::HANDLE_LENGTH)->not->toBe(HandoffCode::LENGTH)
        ->and(HandoffCode::HANDLE_LENGTH)->not->toBe(HandoffCode::SELECTOR_LENGTH);
});

<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Identity\EmailAddressInput;
use OpenTibbStack\Core\Identity\EmailAddressRefusal;

/*
 * The edge check on a typed email address (AGENTS.md rule 22, decision 0017,
 * task T2a).
 *
 * A pure function with no I/O, so this needs no database. What the command does
 * with each refusal is in skeleton/tests/Feature/Identity/IdentityEmailInputTest.
 *
 * The thing worth proving here is the **order** of the checks, because each one
 * exists to protect the one after it. The ordering tests are the ones that would
 * still pass if the checks were reordered and then fail quietly in production,
 * so they assert which refusal comes back rather than only that one did.
 */

/**
 * An address of exactly $length characters whose shape is otherwise valid.
 *
 * The length comes from the domain: RFC 5321 caps a local part at 64 octets and
 * FILTER_VALIDATE_EMAIL enforces it.
 */
function inputOfLength(int $length): string
{
    $local = str_repeat('a', 24).'@';
    $tail = '.invalid';

    $middle = $length - strlen($local) - strlen($tail);

    $domain = '';

    for ($i = 0; $i < $middle; $i++) {
        $domain .= ($i > 0 && $i < $middle - 1 && $i % 60 === 0) ? '.' : 'b';
    }

    return $local.$domain.$tail;
}

it('accepts an ordinary address and folds it', function (): void {
    $input = EmailAddressInput::of('  Max@Example.Invalid  ');

    expect($input->isAcceptable())->toBeTrue()
        ->and($input->address)->toBe('max@example.invalid')
        ->and($input->refusal)->toBeNull()
        ->and($input->length)->toBe(19);
});

it('folds nothing but case and surrounding ASCII whitespace', function (): void {
    // Decision 0017: dots and +tags are one provider's routing conventions, not
    // properties of an address, and folding them would merge two accounts.
    expect(EmailAddressInput::of('max.mustermann@example.invalid')->address)
        ->toBe('max.mustermann@example.invalid')
        ->and(EmailAddressInput::of('max+practice@example.invalid')->address)
        ->toBe('max+practice@example.invalid');
});

it('refuses what cannot be stored, naming why', function (string $typed, EmailAddressRefusal $refusal): void {
    $input = EmailAddressInput::of($typed);

    expect($input->isAcceptable())->toBeFalse()
        ->and($input->address)->toBeNull()
        ->and($input->refusal)->toBe($refusal);
})->with([
    'nothing' => ['', EmailAddressRefusal::Blank],
    'only ASCII whitespace' => ["  \t\r\n", EmailAddressRefusal::Blank],
    'invalid UTF-8' => ["max\xC3\x28@example.invalid", EmailAddressRefusal::Encoding],
    'a lone continuation byte' => ["\x80max@example.invalid", EmailAddressRefusal::Encoding],
    'a non-breaking space' => ["\u{00A0}max@example.invalid", EmailAddressRefusal::Whitespace],
    'a figure space' => ["max\u{2007}@example.invalid", EmailAddressRefusal::Whitespace],
    'a narrow no-break space' => ["max@\u{202F}example.invalid", EmailAddressRefusal::Whitespace],
    'an ideographic space' => ["max@example.invalid\u{3000}", EmailAddressRefusal::Whitespace],
    'a zero-width space' => ["max\u{200B}@example.invalid", EmailAddressRefusal::Whitespace],
    'a right-to-left override' => ["max\u{202E}@example.invalid", EmailAddressRefusal::Whitespace],
    'an inner ASCII space' => ['max mustermann@example.invalid', EmailAddressRefusal::Whitespace],
    'no at sign' => ['not-an-address', EmailAddressRefusal::Shape],
    'no domain' => ['max@', EmailAddressRefusal::Shape],
    'no local part' => ['@example.invalid', EmailAddressRefusal::Shape],
]);

it('refuses a non-ASCII address, which Phase 2 accepts as a limit', function (string $typed): void {
    // FILTER_VALIDATE_EMAIL implements RFC 822 as amended and knows nothing of
    // SMTPUTF8 or punycode, so an internationalised address is refused. This is
    // a recorded limit rather than a defect: a practice whose staff hold such
    // addresses cannot be given accounts under their real address in Phase 2.
    // Lifting it means punycode conversion or a validator of our own, and both
    // change what the Phase 3 keyed hash folds, which is decision 0017's
    // territory.
    expect(EmailAddressInput::of($typed)->refusal)->toBe(EmailAddressRefusal::Shape);
})->with([
    'an internationalised local part' => ['müller@example.invalid'],
    'an internationalised domain' => ['max@exämple.invalid'],
    'both' => ['müller@exämple.invalid'],
]);

it('checks the encoding before it normalises', function (): void {
    // The order that matters most. mb_strtolower() substitutes bytes in invalid
    // UTF-8 rather than failing, so a value normalised first would be stored as
    // something nobody typed — and two mangled addresses can fold onto one
    // another under a unique index.
    //
    // The proof is that the refusal is Encoding and not Shape: the mangled value
    // "max?(@example.invalid" would fail the shape check too, so only the case
    // tells the two orders apart.
    $input = EmailAddressInput::of("max\xC3\x28@example.invalid");

    expect($input->refusal)->toBe(EmailAddressRefusal::Encoding)
        ->and($input->address)->toBeNull()
        // Counting characters in invalid UTF-8 is not a measurement, so none is
        // reported.
        ->and($input->length)->toBe(0);
});

it('checks the whitespace before it normalises', function (): void {
    // trim() strips " \t\n\r\0\x0B" and nothing else, so a leading U+00A0
    // survives it. Refused rather than trimmed, because an address has no
    // whitespace and this one is invisible in a terminal.
    expect(EmailAddressInput::of("\u{00A0}max@example.invalid")->refusal)
        ->toBe(EmailAddressRefusal::Whitespace);
});

it('measures the length after normalising, and reports only the count', function (): void {
    $typed = inputOfLength(EmailAddressInput::MAX_LENGTH + 1);

    $input = EmailAddressInput::of($typed);

    expect(strlen($typed))->toBe(255)
        ->and($input->refusal)->toBe(EmailAddressRefusal::TooLong)
        ->and($input->length)->toBe(255)
        ->and($input->address)->toBeNull();
});

it('accepts an address of exactly the column length', function (): void {
    // The control for the test above. Without it, "255 was refused" and "the
    // check is off by one" are indistinguishable. 254 is RFC 5321's limit on a
    // forward path and is what identities.email holds.
    $typed = inputOfLength(EmailAddressInput::MAX_LENGTH);

    $input = EmailAddressInput::of($typed);

    expect(strlen($typed))->toBe(254)
        ->and($input->isAcceptable())->toBeTrue()
        ->and($input->length)->toBe(254);
});

it('is idempotent on an address it has already accepted', function (): void {
    // What lets the write path and a later lookup fold the same way, which is the
    // whole reason decision 0017 asks for one normalisation function.
    $once = EmailAddressInput::of('Max@Example.Invalid');
    $twice = EmailAddressInput::of((string) $once->address);

    expect($twice->address)->toBe($once->address)
        ->and($twice->isAcceptable())->toBeTrue();
});

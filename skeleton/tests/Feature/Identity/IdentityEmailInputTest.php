<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\CreateIdentityCommand;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\EmailAddressInput;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * What ots:create-identity refuses before it writes anything (AGENTS.md rule 22,
 * decision 0017, task T2a).
 *
 * EmailAddressInput holds the checks and their order; its own unit test proves
 * the order. This file proves the edge: that the command refuses, that no row is
 * written, that nothing is audited — nothing was attempted — and that the refusal
 * never quotes the address back.
 *
 * The three that matter most, and why they are not academic:
 *
 *  - **Invalid UTF-8.** `EmailAddress::normalise()` calls `mb_strtolower()`,
 *    which substitutes bytes rather than failing, so normalising first would
 *    store an address nobody typed.
 *  - **Non-ASCII whitespace.** `trim()` strips " \t\n\r\0\x0B" and nothing else,
 *    so U+00A0 and U+3000 survive it and are invisible in a terminal. Under a
 *    unique index that is a second account for one person.
 *  - **Length.** The column holds 254 characters, and the count is taken after
 *    normalisation because lowercasing can change it.
 *
 * Nothing here runs DDL or calls DB::purge().
 */

uses(RollsBackLandlordRows::class);

/**
 * An address of exactly $length characters whose shape is otherwise valid.
 *
 * A long local part is not an option: RFC 5321 caps it at 64 octets and
 * `FILTER_VALIDATE_EMAIL` enforces that, so the length has to come from the
 * domain — labels of at most 63 characters, under a reserved example domain's
 * shape. The length check runs *before* the shape check, so a refusal test does
 * not depend on this being valid; the acceptance control does, which is why it
 * is built this way.
 */
function t2aAddressOfLength(int $length): string
{
    $local = str_repeat('a', 24).'@';
    $tail = '.invalid';

    $middle = $length - strlen($local) - strlen($tail);

    $domain = '';

    for ($i = 0; $i < $middle; $i++) {
        // A dot every 60 characters, never first and never last, so every label
        // is short enough and none is empty.
        $domain .= ($i > 0 && $i < $middle - 1 && $i % 60 === 0) ? '.' : 'b';
    }

    return $local.$domain.$tail;
}

it('refuses an address the edge check will not accept, and writes nothing', function (
    string $typed,
    string $expected,
): void {
    $baseline = $this->landlordAuditBaseline;
    $before = DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->count();

    $this->artisan('ots:create-identity', ['type' => AccountType::PracticeUser->value])
        ->expectsQuestion('Email address', $typed)
        ->expectsOutputToContain($expected)
        ->expectsOutputToContain('nothing was created')
        ->assertExitCode(CreateIdentityCommand::FAILURE);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->count())->toBe($before)
        // Nothing was attempted and nothing reached the database, so there is
        // nothing to record — the reading ChangeTenantState gives a refusal that
        // attempted nothing.
        ->and(AuditEntry::query()->where('id', '>', $baseline)->count())->toBe(0);
})->with([
    'nothing at all' => ['', 'An email address is required'],
    'only ASCII whitespace' => ["  \t\n", 'An email address is required'],
    // "\xC3\x28" is a truncated two-byte sequence: a valid lead byte followed by
    // a byte that cannot continue it.
    'invalid UTF-8' => ["max\xC3\x28@example.invalid", 'not valid UTF-8'],
    'a leading non-breaking space' => ["\u{00A0}max@example.invalid", 'whitespace or a control character'],
    'a trailing ideographic space' => ["max@example.invalid\u{3000}", 'whitespace or a control character'],
    'a zero-width space inside' => ["max\u{200B}@example.invalid", 'whitespace or a control character'],
    'an inner ASCII space' => ['max mustermann@example.invalid', 'whitespace or a control character'],
    'no at sign' => ['not-an-address', 'does not look like an email address'],
    'no domain' => ['max@', 'does not look like an email address'],
    // FILTER_VALIDATE_EMAIL knows nothing of SMTPUTF8 or punycode. Phase 2
    // accepts the limit and pins it rather than discovering it in production.
    'a non-ASCII local part' => ['müller@example.invalid', 'does not look like an email address'],
    'a non-ASCII domain in Unicode form' => ['max@exämple.invalid', 'does not look like an email address'],
]);

it('refuses an address one character longer than the column, and says only its length', function (): void {
    $typed = t2aAddressOfLength(EmailAddressInput::MAX_LENGTH + 1);

    $this->artisan('ots:create-identity', ['type' => AccountType::PracticeUser->value])
        ->expectsQuestion('Email address', $typed)
        ->expectsOutputToContain('is 255 characters after normalisation')
        ->expectsOutputToContain('the column holds 254')
        ->expectsOutputToContain('decision 0017')
        // Only the count is reported. The value itself is encrypted data.
        ->doesntExpectOutputToContain('example.invalid')
        ->assertExitCode(CreateIdentityCommand::FAILURE);
});

it('accepts an address of exactly the column length', function (): void {
    // The control for the test above. Without it, "255 was refused" and "the
    // check is off by one" are indistinguishable.
    $typed = t2aAddressOfLength(EmailAddressInput::MAX_LENGTH);

    $this->artisan('ots:create-identity', ['type' => AccountType::PracticeUser->value])
        ->expectsQuestion('Email address', $typed)
        ->assertExitCode(CreateIdentityCommand::SUCCESS);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)
        ->where('email', $typed)->exists())->toBeTrue();
});

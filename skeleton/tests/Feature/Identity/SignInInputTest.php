<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\DummyCredential;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\CountsHashOperations;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;

/*
 * What the sign-in screen does with input nobody types (Phase 2 deliverable 3,
 * task T9).
 *
 * A sign-in form is reachable with no identity on a public host, so its two
 * fields are the most exposed input in the platform. Every value below must
 * answer the one refusal, cost exactly one hash comparison, and never produce a
 * 500: a crash is both an outage and an oracle, because it is a different answer
 * from the refusal everything else gets.
 *
 * The password column's own limits — a NUL byte, invalid UTF-8, more than 72
 * bytes — are enforced by the writer and are proved in
 * SetIdentityPasswordCommandTest. Here the same values are *typed at the sign-in
 * screen*, where they are simply a password that does not match.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id.
 */

uses(RollsBackLandlordRows::class, CountsHashOperations::class, RequiresRedis::class);

beforeEach(function (): void {
    $this->requireRedis();

    $identity = app(CreateIdentity::class)->create('input@example.invalid', AccountType::PracticeUser);

    app(SetIdentityPassword::class)->set((int) $identity->id, 'correct horse battery');

    // The dummy hash is warm, so each case below measures an attempt rather than
    // the one-off computation behind it.
    app(DummyCredential::class)->hash();
});

it('refuses input nobody types, with one hash and no crash', function (mixed $email, mixed $password): void {
    $counter = $this->countHashOperations();

    $response = $this->post('http://ots.test/sign-in', [
        'email' => $email,
        'password' => $password,
    ]);

    $response->assertStatus(422)->assertSee('Those sign-in details are not correct.');

    expect($counter->checks)->toBe(1)
        ->and($counter->makes)->toBe(0)
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
})->with([
    // The request body is a tree, so either field can arrive as an array. The
    // controller coerces a non-string to an empty string rather than validating,
    // because a validation error would be a differently shaped answer that says
    // the input was malformed.
    'an array for the address' => [['x'], 'correct horse battery'],
    'an array for the password' => ['input@example.invalid', ['x']],
    'an array for both' => [['x'], ['y']],
    'a nested array' => [['a' => ['b' => 'c']], 'correct horse battery'],
    'empty strings' => ['', ''],
    'a NUL byte in the address' => ["input\0@example.invalid", 'correct horse battery'],
    'a NUL byte in the password' => ['input@example.invalid', "correct horse\0battery"],
    'invalid UTF-8 in the address' => ["input\xB1\x31@example.invalid", 'correct horse battery'],
    'invalid UTF-8 in the password' => ['input@example.invalid', "correct horse\xB1\x31"],
    'a password over 72 bytes' => [
        'input@example.invalid',
        'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ],
    'a very long address' => ['input'.str_repeat('a', 300).'@example.invalid', 'correct horse battery'],
    'a very long password' => ['input@example.invalid', str_repeat('a', 10_000)],
    'whitespace only' => ['   ', '   '],
    'an address that is not an address' => ['not an address', 'correct horse battery'],
]);

it('does not treat a stored value that is not a hash as a password', function (): void {
    // identities.password is a plain column with no check constraint, so a hand
    // edit or a restored backup can leave a literal string there.
    // BcryptHasher::check() throws on one when hashing.bcrypt.verify is true,
    // which would be a 500 on a screen a stranger can reach, for an account they
    // could pick.
    $identity = app(CreateIdentity::class)->create('literal@example.invalid', AccountType::PracticeUser);

    DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->update(['password' => 'not-a-hash']);

    $counter = $this->countHashOperations();

    // Typing the stored string itself is the attack this closes: if the column
    // were compared as a plain value, this would sign somebody in.
    $this->post('http://ots.test/sign-in', [
        'email' => 'literal@example.invalid',
        'password' => 'not-a-hash',
    ])->assertStatus(422)->assertSee('Those sign-in details are not correct.');

    expect($counter->checks)->toBe(1)
        ->and($counter->makes)->toBe(0)
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});

it('does not treat an empty stored value as a password either', function (): void {
    $identity = app(CreateIdentity::class)->create('empty@example.invalid', AccountType::PracticeUser);

    DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->update(['password' => '']);

    $this->post('http://ots.test/sign-in', [
        'email' => 'empty@example.invalid',
        'password' => '',
    ])->assertStatus(422);

    expect(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});

it('still accepts the correct password after all of that', function (): void {
    // The control: the refusals above are about the input and not about a
    // sign-in path that refuses everything.
    $this->post('http://ots.test/sign-in', [
        'email' => 'input@example.invalid',
        'password' => 'correct horse battery',
    ])->assertOk()->assertSee('One more step');
});

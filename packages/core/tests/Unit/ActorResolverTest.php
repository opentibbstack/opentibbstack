<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Audit\ActingIdentity;
use OpenTibbStack\Core\Audit\Actor;
use OpenTibbStack\Core\Audit\ActorResolver;
use OpenTibbStack\Core\Audit\OsUser;
use OpenTibbStack\Core\Enums\ActorType;

/*
 * Who an audit entry is about (tasks T-A2 and T14).
 *
 * Four answers, in a fixed order: a pinned identity, a console process, a
 * signed-in account, and the application acting on its own. The order is the
 * decision — see the class docblock for why the console check stays ahead of the
 * guard — so every branch is asserted here, including the two failure shapes
 * (an unreachable landlord and a recursive resolve) that a feature test cannot
 * reach without pulling a database down.
 *
 * This is the file the class was built to be testable by: the process kind and
 * the signed-in id arrive as closures, so no application is booted and no guard
 * exists.
 */

/**
 * @param  Closure|null  $signedIn  A `Closure(): ?int`, or null for nobody.
 */
function resolverFor(
    bool $console,
    string $osLabel = 'practice.admin',
    ?Closure $signedIn = null,
    ?ActingIdentity $acting = null,
): ActorResolver {
    return new ActorResolver(
        new OsUser(
            'Linux',
            static fn (string $variable): ?string => null,
            static fn (): ?string => $osLabel,
        ),
        static fn (): bool => $console,
        $acting ?? new ActingIdentity,
        $signedIn ?? static fn (): ?int => null,
    );
}

it('labels a console process with the operating-system account', function (): void {
    $actor = resolverFor(console: true)->resolve();

    expect($actor->type)->toBe(ActorType::Cli)
        ->and($actor->label)->toBe('practice.admin')
        ->and($actor->id)->toBeNull();
});

it('labels a request with nobody signed in as the system', function (): void {
    $actor = resolverFor(console: false)->resolve();

    expect($actor->type)->toBe(ActorType::System)
        ->and($actor->label)->toBe('system')
        ->and($actor->id)->toBeNull();
});

it('does not look up the operating-system account for a request', function (): void {
    // A web request has no shell behind it, and the lookup costs a syscall.
    $looked = false;

    $resolver = new ActorResolver(
        new OsUser(
            'Linux',
            static fn (string $variable): ?string => null,
            static function () use (&$looked): ?string {
                $looked = true;

                return 'should-not-be-read';
            },
        ),
        static fn (): bool => false,
        new ActingIdentity,
        static fn (): ?int => null,
    );

    $resolver->resolve();

    expect($looked)->toBeFalse();
});

it('names the signed-in account on a request', function (): void {
    $actor = resolverFor(console: false, signedIn: static fn (): ?int => 42)->resolve();

    expect($actor->type)->toBe(ActorType::User)
        ->and($actor->id)->toBe(42)
        ->and($actor->label)->toBe('identity:42');
});

it('names the pinned identity ahead of everything else', function (): void {
    // The branch the sign-in path uses, and the only one a feature test reaches
    // without rebinding anything: the suite runs with runningInConsole() true,
    // so a pinned identity has to win over the console branch or the two entries
    // written while the guard cannot say would be `cli` in every test.
    $acting = new ActingIdentity;
    $actor = null;

    $acting->whileActingAs(7, static function () use ($acting, &$actor): void {
        $actor = resolverFor(
            console: true,
            signedIn: static fn (): ?int => 42,
            acting: $acting,
        )->resolve();
    });

    expect($actor)->toBeInstanceOf(Actor::class)
        ->and($actor?->type)->toBe(ActorType::User)
        ->and($actor?->id)->toBe(7)
        ->and($actor?->label)->toBe('identity:7');
});

it('puts the pin back when the work is done', function (): void {
    $acting = new ActingIdentity;

    $acting->whileActingAs(7, static fn (): null => null);

    expect($acting->identityId())->toBeNull();
});

it('puts the pin back when the work throws', function (): void {
    $acting = new ActingIdentity;

    expect(static fn () => $acting->whileActingAs(7, static fn (): never => throw new RuntimeException('audit failed')))
        ->toThrow(RuntimeException::class);

    // A throw must not leak an identity into the next entry written in the same
    // request: the sign-in audit write throws on purpose when the landlord is
    // unreachable.
    expect($acting->identityId())->toBeNull();
});

it('restores a nested pin rather than clearing it', function (): void {
    $acting = new ActingIdentity;
    $inner = null;

    $acting->whileActingAs(7, static function () use ($acting, &$inner): void {
        $acting->whileActingAs(9, static function () use ($acting, &$inner): void {
            $inner = $acting->identityId();
        });
    });

    expect($inner)->toBe(9)
        ->and($acting->identityId())->toBeNull();
});

it('does not ask the guard in the console', function (): void {
    // A console process has no request and no session, so the lookup would
    // answer nothing and cost a query on the landlord database.
    $asked = false;

    resolverFor(console: true, signedIn: static function () use (&$asked): ?int {
        $asked = true;

        return 42;
    })->resolve();

    expect($asked)->toBeFalse();
});

it('falls back to the system when the signed-in lookup fails', function (): void {
    // The lookup is a query on the landlord database. An unreachable landlord
    // must not turn an audited write into a 500 — the write itself runs on the
    // same connection and fails honestly a moment later, which is also why
    // nothing is reported from here — and the label is not `unknown`, which
    // decision 0016 reserves for an actor the system cannot name rather than one
    // it cannot look up.
    $actor = resolverFor(
        console: false,
        signedIn: static fn (): ?int => throw new RuntimeException('SQLSTATE[HY000] [2002]'),
    )->resolve();

    expect($actor->type)->toBe(ActorType::System)
        ->and($actor->id)->toBeNull();
});

it('answers the system rather than recursing', function (): void {
    // If working out the actor ever causes an audited write of its own, the
    // inner resolve must not resolve the actor again. Nothing does this today;
    // this guards a model event or a user provider a later phase adds.
    $resolver = null;
    $inner = null;

    $resolver = resolverFor(console: false, signedIn: static function () use (&$resolver, &$inner): ?int {
        $inner = $resolver?->resolve();

        return 42;
    });

    $outer = $resolver->resolve();

    expect($inner?->type)->toBe(ActorType::System)
        ->and($inner?->id)->toBeNull()
        ->and($outer->type)->toBe(ActorType::User)
        ->and($outer->id)->toBe(42);
});

it('builds a user label from the id and takes no label at all', function (): void {
    // Decision 0022 section 2: the label is `identity:<id>` and never an email
    // address. The method takes no label, which is the guarantee — a caller that
    // cannot pass one cannot pass an address — and the spelling is decision 0020
    // section 4's, which already made the `otpauth://` label the same thing.
    $actor = Actor::user(42);

    expect($actor->type)->toBe(ActorType::User)
        ->and($actor->id)->toBe(42)
        ->and($actor->label)->toBe(Actor::USER_LABEL_PREFIX.'42')
        ->and((new ReflectionMethod(Actor::class, 'user'))->getNumberOfParameters())->toBe(1);
});

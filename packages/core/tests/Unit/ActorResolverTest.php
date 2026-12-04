<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Audit\Actor;
use OpenTibbStack\Core\Audit\ActorResolver;
use OpenTibbStack\Core\Audit\OsUser;
use OpenTibbStack\Core\Enums\ActorType;

/*
 * Who an audit entry is about (task T-A2).
 *
 * Phase 1 has two answers: a console process is a human at a terminal, and
 * anything else is the application acting on its own. The third, an
 * authenticated OTS account, arrives with accounts in Phase 2 and belongs in
 * this one class so every audited write path gains it at once.
 */

function resolverFor(bool $console, string $osLabel = 'practice.admin'): ActorResolver
{
    return new ActorResolver(
        new OsUser(
            'Linux',
            static fn (string $variable): ?string => null,
            static fn (): ?string => $osLabel,
        ),
        static fn (): bool => $console,
    );
}

it('labels a console process with the operating-system account', function (): void {
    $actor = resolverFor(console: true)->resolve();

    expect($actor->type)->toBe(ActorType::Cli)
        ->and($actor->label)->toBe('practice.admin')
        ->and($actor->id)->toBeNull();
});

it('labels anything else as the system', function (): void {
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
    );

    $resolver->resolve();

    expect($looked)->toBeFalse();
});

it('carries an id and a label for a user actor, ready for Phase 2', function (): void {
    // The label is a person's name often enough that it is stored encrypted
    // like any other name (decision 0016); the id is the handle queries use.
    $actor = Actor::user(42, 'Dr A. Practitioner');

    expect($actor->type)->toBe(ActorType::User)
        ->and($actor->id)->toBe(42)
        ->and($actor->label)->toBe('Dr A. Practitioner');
});

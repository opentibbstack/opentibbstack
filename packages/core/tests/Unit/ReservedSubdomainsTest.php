<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\SubdomainRefusal;
use OpenTibbStack\Core\Tenancy\ReservedSubdomains;
use OpenTibbStack\Core\Tenancy\SubdomainRules;

/*
 * The reserved subdomain list (Phase 1 deliverable 3, acceptance check
 * "reserved subdomains are refused at creation").
 *
 * The list is approved content, so this file is where a quiet edit to it
 * fails: the names MASTERPLAN.md names are pinned, the two development tenants
 * are pinned as *not* reserved, and every entry has to be a name somebody could
 * actually have typed.
 */

it('reserves every name MASTERPLAN.md deliverable 3 names', function (string $name): void {
    expect(ReservedSubdomains::all())->toContain($name);
})->with(['admin', 'api', 'auth', 'www', 'my']);

it('refuses every reserved name, and refuses it as reserved', function (): void {
    $rules = new SubdomainRules;

    foreach (ReservedSubdomains::all() as $name) {
        expect($rules->refusalFor($name))->toBe(
            SubdomainRefusal::Reserved,
            "[{$name}] is in the reserved list but was not refused as reserved.",
        );
    }
});

it('cannot be bypassed by case or by padding', function (): void {
    // The bypass test. A reserved name dressed up in capitals or wrapped in
    // whitespace must never be accepted. It is refused by an earlier rule
    // rather than as Reserved, which is the point: the checker refuses the
    // variant instead of normalising it into the reserved name and then
    // accepting some third value.
    $rules = new SubdomainRules;

    foreach (ReservedSubdomains::all() as $name) {
        $variants = [
            strtoupper($name) => SubdomainRefusal::NotLowercase,
            ucfirst($name) => SubdomainRefusal::NotLowercase,
            ' '.$name => SubdomainRefusal::Whitespace,
            $name.' ' => SubdomainRefusal::Whitespace,
            "\t".$name => SubdomainRefusal::Whitespace,
            $name."\n" => SubdomainRefusal::Whitespace,
            ' '.strtoupper($name).' ' => SubdomainRefusal::Whitespace,
        ];

        foreach ($variants as $variant => $expected) {
            // An all-numeric name would arrive here as an int array key, and
            // no reserved name is all numeric, but cast rather than trust it.
            $variant = (string) $variant;

            // A name with no letter in it has no distinct uppercase form, so
            // there is nothing for the case rules to say about it.
            if ($variant === $name) {
                continue;
            }

            expect($rules->refusalFor($variant))->not->toBeNull(
                "A variant of the reserved name [{$name}] was accepted.",
            )->and($rules->refusalFor($variant))->toBe(
                $expected,
                "A variant of the reserved name [{$name}] was refused for the wrong reason.",
            );
        }
    }
});

it('holds only names that could have been typed in the first place', function (): void {
    // Every entry has to satisfy the format rules in its own right. An entry
    // that is malformed — a capital, a space, a dot, two hyphens, 64
    // characters — could never be typed anyway, and an unreachable entry hides
    // a real gap behind a list that looks longer than it is. Checked against
    // the rules directly rather than through refusalFor(), which answers
    // Reserved for these names and so cannot see a malformed one.
    foreach (ReservedSubdomains::all() as $name) {
        expect(preg_match('/\A[a-z0-9-]+\z/D', $name))->toBe(1, "[{$name}] has an illegal character.")
            ->and(strlen($name))->toBeLessThanOrEqual(SubdomainRules::MAX_LENGTH, "[{$name}] is too long.")
            ->and(str_starts_with($name, '-'))->toBeFalse("[{$name}] starts with a hyphen.")
            ->and(str_ends_with($name, '-'))->toBeFalse("[{$name}] ends with a hyphen.")
            ->and(str_contains($name, '--'))->toBeFalse("[{$name}] has two hyphens in a row.");
    }
});

it('is lowercase, unique and sorted', function (): void {
    $names = ReservedSubdomains::all();
    $sorted = $names;
    sort($sorted);

    expect($names)->toBe(array_values(array_unique($names)))
        ->and($names)->toBe($sorted)
        ->and(array_filter($names, static fn (string $name): bool => $name !== strtolower($name)))->toBe([]);
});

it('covers the host groups the list exists for', function (string $name): void {
    expect(ReservedSubdomains::all())->toContain($name);
})->with([
    // The central sign-in host and the patient portal: the two hosts a tenant
    // would shadow under the shared wildcard certificate (Phase 2 deliverable
    // 3, Phase 9 deliverable 7).
    'central sign-in' => 'auth',
    'central sign-in alias' => 'login',
    'patient portal' => 'my',
    'patient portal alias' => 'portal',

    // Mail and name service: a tenant here breaks delivery or resolution for
    // every other tenant.
    'mail' => 'mail',
    'smtp' => 'smtp',
    'name server' => 'ns1',
    'mail auto-configuration' => 'autodiscover',
    'proxy auto-discovery' => 'wpad',
    'mail transport security policy' => 'mta-sts',
    'file transfer' => 'ftp',
    'rfc 2142 role name' => 'postmaster',
    'the address phishing is reported to' => 'abuse',

    // Static and asset hosts: a tenant here serves script from a host the
    // platform's own pages are liable to trust.
    'asset host' => 'static',
    'cdn' => 'cdn',
    'image host' => 'images',

    // Platform operations.
    'platform admin' => 'admin',
    'api' => 'api',
    'webhooks' => 'webhooks',
    'key store' => 'keys',
]);

it('leaves the development tenants usable', function (string $name): void {
    // skeleton/README.md creates these as real tenants on ots.test. Reserving
    // one would break the documented first run.
    expect(ReservedSubdomains::all())->not->toContain($name);
})->with(['demo', 'clinic-two']);

it('is a final class with one way in', function (): void {
    $list = new ReflectionClass(ReservedSubdomains::class);

    $methods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        $list->getMethods(ReflectionMethod::IS_PUBLIC),
    );

    expect($list->isFinal())->toBeTrue()
        ->and($methods)->toBe(['all']);
});

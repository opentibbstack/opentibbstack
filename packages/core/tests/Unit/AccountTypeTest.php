<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\AccountType;

/*
 * The account types (decision 0004, Phase 2 deliverable 2, task T2).
 *
 * The backed values sit in the `account_type` column of the landlord
 * `identities` table, and the column is a MySQL ENUM whose value list is
 * written in this order, so this file pins both the vocabulary and its order:
 * renaming a value is a data migration and a proposal, and reordering the cases
 * silently retypes every stored row. Both start with a failure here.
 */

it('has exactly the four types MASTERPLAN deliverable 2 names', function (): void {
    // "Account types: `platform admin`, `practice user`, `patient`,
    // `third party`." Four, in that order, and no fifth — not an `api client`,
    // not a `service account`, not a `system` type. A scheduled command and a
    // queued job act as the framework rather than as an account, and the audit
    // log records them by actor type instead (decision 0016).
    $values = array_map(static fn (AccountType $type): string => $type->value, AccountType::cases());

    expect($values)->toBe(['platform-admin', 'practice-user', 'patient', 'third-party']);
});

it('reads each type back from its stored value', function (string $value): void {
    expect(AccountType::from($value)->value)->toBe($value);
})->with(['platform-admin', 'practice-user', 'patient', 'third-party']);

it('refuses a type MASTERPLAN does not name', function (string $value): void {
    // The spaced spellings are in the dataset on purpose. MASTERPLAN and
    // decision 0004 write the types with spaces, and the stored form is
    // hyphenated, so the prose spelling must not resolve: anything that fell
    // back to it would be writing a value the column cannot hold.
    expect(AccountType::tryFrom($value))->toBeNull();
})->with([
    'platform admin',
    'practice user',
    'third party',
    'superuser',
    'staff',
    'api-client',
    'PATIENT',
    '',
]);

it('carries no behaviour of its own', function (): void {
    // Decision 0004: "Account type decides how someone signs in. Role decides
    // what they can do. Never use one as a shortcut for the other." What a type
    // permits is enforcement and happens on the server in one place per path —
    // task T9 refuses patient and third-party accounts at sign-in, task T14
    // enforces MFA for practice users and platform admins. A requiresMfa() or a
    // maySignIn() here would invite a caller to decide locally, which is how a
    // check ends up in the UI only (AGENTS.md rule 16).
    $declared = array_values(array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        array_filter(
            (new ReflectionClass(AccountType::class))->getMethods(),
            static fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === AccountType::class,
        ),
    ));

    // cases(), from() and tryFrom() come with every backed enum.
    expect(array_diff($declared, ['cases', 'from', 'tryFrom']))->toBe([]);
});

it('is published surface in the enum namespace', function (): void {
    // Decision 0014 section 2 lists Enums as public API and section 3 maps the
    // namespace to CorePublic, which is the layer a landlord model is allowed to
    // depend on. An enum somewhere else would be CoreInternal, and Identity
    // referencing it would be a Deptrac violation rather than a published type.
    expect(AccountType::class)->toStartWith('OpenTibbStack\Core\Enums\\');
});

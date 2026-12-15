<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * What kind of account a central identity is (decision 0004, Phase 2
 * deliverable 2).
 *
 * Four types, and MASTERPLAN names all four: "Account types: `platform admin`,
 * `practice user`, `patient`, `third party`. Patient and third-party types are
 * created now but get their screens in Phase 9." There is no fifth type, and no
 * type for a non-human actor: a scheduled command and a queued job act as the
 * framework, not as an account, and the audit log records them by actor type
 * instead (decision 0016).
 *
 * What each type means:
 *
 *  - platform admin: the host's own staff. Signs in centrally, may impersonate
 *    a tenant user (deliverable 12), and must hold MFA (deliverable 5).
 *  - practice user: a doctor, a nurse or an administrator at one or more
 *    practices. Signs in centrally and is handed off to a tenant subdomain
 *    (deliverable 3), and must hold MFA.
 *  - patient: a person whose records a practice holds. Created from Phase 2,
 *    but the patient portal and its own subdomain are Phase 9 deliverable 7.
 *  - third party: someone a patient has invited, Phase 9 deliverable 9.
 *
 * The backed values are the wire format: they are what sits in the
 * `account_type` column of the landlord `identities` table, so renaming one is
 * a data migration and, because this enum is published surface (decision 0014
 * section 2), a proposal as well. The values are hyphenated rather than spaced
 * for the reason `TenantState` hyphenates `read-only`: a stored value ends up
 * in a log line, a config key and a command argument, and a space in one of
 * those is a quoting bug waiting to happen.
 *
 * ## The order of the cases is append-only
 *
 * The column is a MySQL `ENUM` whose value list is written in this order, so
 * the position of a case is stored on disk as its internal index. Reordering
 * the cases here, or removing one, silently retypes every existing row.
 * A new type is appended at the end, by a new migration, and never inserted in
 * the middle. `IdentitySchemaShapeTest` asserts the schema's value list against
 * `AccountType::cases()` in order, so a reorder fails the suite rather than
 * corrupting data.
 *
 * ## This enum decides nothing
 *
 * No `requiresMfa()`, no `maySignIn()`, no `isStaff()`. Decision 0004 is
 * explicit that "account type decides how someone signs in. Role decides what
 * they can do. Never use one as a shortcut for the other" — and deciding what a
 * type permits is enforcement, which happens on the server in one place per
 * path: the sign-in refusal for patient and third-party accounts is task T9 and
 * MFA enforcement is task T14. A predicate here would invite a caller to make
 * that decision locally, which is exactly how a check ends up in the UI only
 * (AGENTS.md rule 16). The same reasoning `TenantState` gives, for the same
 * reason.
 *
 * Nothing in task T2 reads this type to permit or refuse anything, and nothing
 * writes it: the column exists and no code path fills it. Task T2a ships the
 * first writer and treats the type as set-once — changing an account type is
 * not a supported operation in Phase 2.
 */
enum AccountType: string
{
    case PlatformAdmin = 'platform-admin';

    case PracticeUser = 'practice-user';

    case Patient = 'patient';

    case ThirdParty = 'third-party';
}

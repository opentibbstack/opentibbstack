# Contributing to OpenTibbStack

OTS handles patient data. Tenant isolation, encryption, access control and audit come before speed of delivery.

`AGENTS.md` is the authority on how work is done in this repository, for humans and AI coders alike. This file summarises it and tells you how to run the checks. Where the two differ, **`AGENTS.md` wins** — read it in full before your first change.

## Reporting a security problem

Do not open an issue or a pull request. Follow [`SECURITY.md`](SECURITY.md).

## Before you write code

1. Read [`AGENTS.md`](AGENTS.md) in full.
2. Find the current phase and its acceptance checks in [`MASTERPLAN.md`](MASTERPLAN.md).
3. Read the decision files that the phase lists, in `docs/decisions/`.

Decisions in `docs/decisions/` are not open for reinterpretation in a pull request. If one blocks you or looks wrong, write a proposal in `docs/decisions/proposals/NNNN-short-title.md` (affected decision, problem, options, recommendation, impact on security and upgrades) and stop. Only a human accepts a proposal.

Work only on the phase and task you were given. Do not build ahead, and do not invent requirements — ask instead. A short question costs less than a wrong build.

## The workflow

1. **Read** — task, current phase, listed decisions.
2. **Plan** — the files you will add or change, the tests you will write, the risks. Wait for approval if the plan touches security, tenancy, encryption, audit or a public contract.
3. **Build** — small commits, one concern each.
4. **Check** — run the full check command (below) and read its real output.
5. **Report** — use the template in `AGENTS.md` section 6, with the check output pasted in.

A change is done only when it meets the Definition of done in `AGENTS.md` section 8.

## The full check command

```sh
cd skeleton
composer check
```

It runs, stopping at the first failure:

1. Pint — code style and `declare(strict_types=1);`, skeleton.
2. Pint — code style and `declare(strict_types=1);`, `packages/`.
3. PHPStan at level max, including the OTS banned-call and architecture rules.
4. Deptrac — architecture layers and the public model API (decision 0014).
5. Pest — the test suite, which includes the MPL 2.0 file header check (see below).

Never delete, skip or weaken a test, a static-analysis rule or a CI check to make your change pass. If a check fails and you cannot fix it without breaking a rule in `AGENTS.md`, stop and ask.

First-time setup, the database and user names, and the wildcard subdomains used for tenants are in the local development guide, [`skeleton/README.md`](skeleton/README.md).

## Licence and file headers

The framework is MPL 2.0. The licence text is in [`LICENSE`](LICENSE), copied unchanged into each package.

Every PHP file in the framework carries the MPL 2.0 header, directly after `<?php` and before `declare(strict_types=1);`:

```php
<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);
```

`skeleton/tests/Architecture/MplHeaderTest.php` enforces this, inside the test step of the full check command. It walks `packages/` and `skeleton/tools/`, so **a new package or module is covered the moment its first file lands** — there is no path list to maintain. The test reads the expected header out of `pint-header.json`, so the check and the fixer cannot drift apart. A failure names the exact files.

Pint fixes a missing header for you, by directory:

```sh
cd skeleton
php vendor/laravel/pint/builds/pint --config ../pint-header.json ../packages tools
```

**Run that fixer after plain `pint`, not before.** Pint's `header_comment` and `declare_strict_types` fixers disagree about which of the two comes first: given a file with a header and no `declare`, the strict fixer puts `declare` *above* the header; given a file with `declare` and no header, the header fixer puts the header *above* `declare`, which is the canonical order shown above. So the header fixer must run last. The header test asserts only that the header is present, not where it sits, so neither order can deadlock the full check command.

The skeleton started from `laravel/laravel`, which is MIT. That notice is kept in [`skeleton/NOTICE`](skeleton/NOTICE). Files under `skeleton/` that come from the Laravel skeleton do not carry the MPL header; `skeleton/tools/` is OTS code and does.

## Dependencies

Do not add, upgrade or remove a Composer or npm dependency without human approval. Name the package, the version, the licence and the reason in your pull request or report. No assets from third-party CDNs. No UI kit other than the OTS component set.

## Code conventions

- PHP 8.4, `declare(strict_types=1);` in every file. Pint's `declare_strict_types` rule, set in [`skeleton/pint.json`](skeleton/pint.json), enforces it in steps 1 and 2 of the full check command and adds it for you when you run `pint` without `--test`. The one file no checker reaches is `skeleton/artisan`, because it has no `.php` extension — keep its `declare` line by hand.
- Laravel conventions for naming and structure unless a decision file says otherwise.
- English for code, comments and docs.
- Public contracts (interfaces, helper functions, events, manifest format) are versioned. Changing one needs a proposal.
- Development runs on Windows, production on Ubuntu. Forward slashes in paths, no Windows-only commands in project scripts, LF line endings (`.gitattributes` enforces this).

## Tests

New code has tests. A bug fix has a test that failed before the fix. Anything touching tenant data ships with a test proving tenant A cannot see or change tenant B's data.

## Data

Development data is fake. Never ask for, paste or generate real patient data, and never commit personal or clinical data in fixtures, logs or test output.

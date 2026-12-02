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

1. Pint — code style, skeleton.
2. Pint — code style, `packages/`.
3. Pint — the MPL 2.0 file header (see below).
4. PHPStan at level max, including the OTS banned-call and architecture rules.
5. Deptrac — architecture layers and the public model API (decision 0014).
6. Pest — the test suite.

Never delete, skip or weaken a test, a static-analysis rule or a CI check to make your change pass. If a check fails and you cannot fix it without breaking a rule in `AGENTS.md`, stop and ask.

First-time setup is `cd skeleton && composer setup`. The local development guide, including the wildcard subdomains used for tenants, is Phase 0 deliverable 8 and is not written yet; ask if you are blocked on it.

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

Step 3 of the full check command enforces this with Pint's `header_comment` rule, configured in [`pint-header.json`](pint-header.json). Pint fixes a missing header for you:

```sh
cd skeleton
php vendor/laravel/pint/builds/pint --config ../pint-header.json ../packages/core/src ../packages/core/tests ../packages/ui/src ../packages/ui/tests tools
```

**When you add a package**, add its `src` and `tests` directories to that path list in the `check` script in `skeleton/composer.json`. Pint has no "include this tree" setting, and a shell glob does not expand reliably in a Composer script on Windows, so the paths are listed one by one. A package whose paths are missing from the list is not checked, which is a silent hole — and Pint errors on a path that does not exist, so add the directories and the package in the same change.

The skeleton started from `laravel/laravel`, which is MIT. That notice is kept in [`skeleton/NOTICE`](skeleton/NOTICE). Files under `skeleton/` that come from the Laravel skeleton do not carry the MPL header; `skeleton/tools/` is OTS code and does.

## Dependencies

Do not add, upgrade or remove a Composer or npm dependency without human approval. Name the package, the version, the licence and the reason in your pull request or report. No assets from third-party CDNs. No UI kit other than the OTS component set.

## Code conventions

- PHP 8.4, `declare(strict_types=1);` in every file.
- Laravel conventions for naming and structure unless a decision file says otherwise.
- English for code, comments and docs.
- Public contracts (interfaces, helper functions, events, manifest format) are versioned. Changing one needs a proposal.
- Development runs on Windows, production on Ubuntu. Forward slashes in paths, no Windows-only commands in project scripts, LF line endings (`.gitattributes` enforces this).

## Tests

New code has tests. A bug fix has a test that failed before the fix. Anything touching tenant data ships with a test proving tenant A cannot see or change tenant B's data.

## Data

Development data is fake. Never ask for, paste or generate real patient data, and never commit personal or clinical data in fixtures, logs or test output.

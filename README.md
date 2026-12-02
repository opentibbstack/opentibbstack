# OpenTibbStack (OTS)

An open-source, multi-tenant framework for building medical practice software, on Laravel 13
and PHP 8.4. Each tenant is a medical practice with its own MySQL database and its own
subdomain.

OTS handles patient data, so tenant isolation, encryption, access control and audit come
before speed of delivery. Those are not features bolted on later — they are the parts being
built first.

Licensed under the [Mozilla Public License 2.0](LICENSE).

## Status: Phase 0 — foundations

**Not production-ready. Nothing is released. There is no feature code yet.**

Phase 0 builds the repository and the automated checks that every later phase is held to:
the package layout, the thin Laravel skeleton, the full check command, the architecture
rules, CI and the licence headers. Tenancy itself starts in Phase 1.

The build is planned as eleven phases in [`MASTERPLAN.md`](MASTERPLAN.md), each with its own
acceptance checks and a human sign-off. Do not deploy this to anything that holds real
patient data.

## Repository layout

```
packages/core/           the framework core
packages/ui/             the OTS component set and theme layer
packages/modules/        first-party modules (storage, patient index, AI)
skeleton/                thin Laravel app that consumes the packages
skeleton/tools/          OTS static-analysis rules (PHPStan)
docs/decisions/          agreed decisions, numbered and dated
scripts/                 developer helpers (Windows PowerShell)
```

Feature code belongs in the packages. The skeleton stays thin.

## Setup

Prerequisites — PHP 8.4, Composer, MySQL 8.4 LTS, Node 22, the required PHP extensions, two
databases and a MySQL user — are listed in the local development guide, with a script that
checks them for you and the exact `CREATE DATABASE` statements:

**→ [`skeleton/README.md`](skeleton/README.md)**

Once those are in place:

```sh
cd skeleton
composer setup     # install, create .env, generate the app key, migrate, build assets
composer check     # the full check command: must pass before you report any task as done
```

Then set `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` in `skeleton/.env`. Tenants live on
wildcard subdomains (`demo.ots.test`), which needs a little local DNS and web-server setup —
also in the guide.

Development data is fake. Never put real patient data in this app, its databases, its
fixtures or its logs.

## The full check command

One command runs everything: code style and strict types (Pint), static analysis at level
max with the OTS banned-call and architecture rules (PHPStan), the architecture layers
(Deptrac) and the test suite including the MPL header check (Pest).

```sh
cd skeleton && composer check
```

It also runs in CI on every push and pull request, together with a Composer and npm
vulnerability audit.

## Contributing

- [`AGENTS.md`](AGENTS.md) — the rules every contributor works under, human or AI. Read it
  in full before your first change. It wins over every other document here.
- [`CONTRIBUTING.md`](CONTRIBUTING.md) — the workflow, the checks and the conventions.
- [`MASTERPLAN.md`](MASTERPLAN.md) — the phases, their deliverables and their acceptance
  checks.
- [`docs/decisions/`](docs/decisions/) — the agreed decisions. They are not reinterpreted in
  a pull request; if one blocks you, write a proposal and stop.
- [`CHANGELOG.md`](CHANGELOG.md) — what changed.

## Security

Do not open an issue or a pull request for a vulnerability. Report it privately through
GitHub private vulnerability reporting, as described in [`SECURITY.md`](SECURITY.md), and use
fake data in the report.

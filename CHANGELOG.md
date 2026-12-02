# Changelog

All notable changes to OpenTibbStack are documented in this file.

The format is based on [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Core and each module are versioned separately. Public contracts change only in a
major version, and a contract is marked deprecated for at least one minor release
before it is removed. Every release lists its changes, its migrations and its
upgrade steps.

## [Unreleased]

Phase 0 — Foundations. Nothing released yet.

### Added

- Monorepo layout: `packages/core`, `packages/ui`, `packages/modules` and the thin
  `skeleton` Laravel 13 application, with the vendor and namespace names fixed by
  decision 0013.
- Core service provider discovery from the skeleton, MySQL-only database
  configuration, and a guard that refuses to run tests against a non-test database.
- Full check command, `cd skeleton && composer check`: Pint, PHPStan, Deptrac and
  Pest, stopping at the first failure.
- PHPStan at level max, with banned-call rules (no cryptographic primitives outside
  the encryption service, no raw SQL concatenation) proven by fixtures.
- Architecture layers, the public model API and the landlord/tenant and module
  boundary rules, enforced by Deptrac and custom PHPStan rules (decision 0014).
- MPL 2.0 `LICENSE` at the repository root and in each package, and the MPL 2.0
  file header enforced on every framework PHP file by Pint's `header_comment` rule
  as a step of the full check command.
- `skeleton/NOTICE`, keeping the MIT notice of `laravel/laravel`, which the
  skeleton is derived from.
- `SECURITY.md` (GitHub private vulnerability reporting, response times, supported
  versions), `CONTRIBUTING.md` and this changelog.
- GitHub Actions CI in `.github/workflows/ci.yml`, on every push and pull request to
  `main`: one job runs the full check command on Ubuntu with PHP 8.4 and a MySQL 8.4
  service, a second job runs `composer audit` and `npm audit --audit-level=high` and
  fails on any finding. Read-only token permissions and every third-party action
  pinned to a full commit SHA.
- `skeleton/package-lock.json`, so the npm audit runs against a pinned dependency tree.
- `.github/dependabot.yml` for the GitHub Actions ecosystem, weekly, so the pinned
  action SHAs get update pull requests.
- Local development guide in `skeleton/README.md`: requirements, database and user names,
  wildcard subdomains on `ots.test` for Windows and Ubuntu, the daily commands and
  troubleshooting. Replaces the stock Laravel skeleton README.
- Root `README.md`: what OTS is, the Phase 0 status, the setup sequence and links to
  `AGENTS.md`, `MASTERPLAN.md`, `CONTRIBUTING.md`, `SECURITY.md` and the decisions.
- `declare(strict_types=1);` enforced by Pint's `declare_strict_types` rule in the new
  `skeleton/pint.json`, as part of the full check command.
- MPL 2.0 header enforced by `skeleton/tests/Architecture/MplHeaderTest.php`, which walks
  `packages/` and `skeleton/tools/` and reads the expected header from `pint-header.json`.

### Changed

- The full check command no longer has a Pint `header_comment` step with a hand-maintained
  path list. The header is checked by a test instead, so a new package or module is covered
  the moment its first file lands rather than when someone remembers to extend the list.
  `pint-header.json` stays as the fixer, now invoked on directories.
- `declare(strict_types=1);` added to the 27 files from the stock Laravel skeleton that
  lacked it, 26 by Pint and `skeleton/artisan` by hand, since Pint only sees `.php` files.
  The three stock migrations also picked up Pint's canonical brace formatting.
- `skeleton/.env.example`: `APP_NAME=OpenTibbStack` and `APP_URL=http://ots.test`, matching
  the local development guide.

### Removed

- Bunny Fonts. The stock Laravel skeleton pulled Instrument Sans from `fonts.bunny.net`,
  which the browser fetched in development and the Vite build fetched at build time, and
  `AGENTS.md` rule 31 forbids assets loaded from third-party CDNs. The `bunny()` entry and
  the fonts helper import are gone from `skeleton/vite.config.js`, the `@fonts` directive is
  gone from `welcome.blade.php`, and the theme in `resources/css/app.css` now names the
  system font stack. No dependency was added or removed.

[Unreleased]: https://github.com/opentibbstack/opentibbstack/commits/main

# 0013 — Package naming, CI host and security contact

Status: Agreed
Date: 2026-12-01
Affects: 0001, 0009

Recorded by an AI coder at Max's explicit instruction, as the one exception to `AGENTS.md` rule 2. Max approved the contents before it was written. This file closes the "Name availability: Packagist vendor, GitHub organisation, domain, trademark" open item in `MASTERPLAN.md` for the purpose of Phase 0 package naming.

## Decision

### Composer vendor and package names

- **Vendor:** `opentibbstack`.
- **Core package:** `opentibbstack/core`.
- **Component set and theme layer:** `opentibbstack/ui`.
- **App skeleton:** `opentibbstack/skeleton`.
- **Modules:** `opentibbstack/module-<name>`, one package per module, lower case, hyphenated (for example `opentibbstack/module-storage`).

### PHP namespaces

- **Core:** `OpenTibbStack\Core\`.
- **UI:** `OpenTibbStack\Ui\`.
- **Modules:** `OpenTibbStack\Modules\<Name>\`, with `<Name>` in StudlyCase (for example `OpenTibbStack\Modules\Storage\`).

### CI

- **CI host:** GitHub Actions.
- The GitHub repository is created by Max before Phase 0 task T6 (CI pipeline). Tasks before T6 do not depend on it.

### Security contact

- Vulnerabilities are reported through **GitHub private vulnerability reporting** on the repository.
- There is no security email address. `SECURITY.md` names the GitHub reporting channel only.

## Why

- Phase 0 cannot create `composer.json` files, PSR-4 prefixes or MPL 2.0 file headers without fixed names, and every later phase inherits them.
- One vendor for core, UI and every first-party module keeps the published contracts discoverable and makes the module naming rule mechanical.
- GitHub Actions is the CI host that matches where the repository will live, so the full check command runs in one place.
- GitHub private vulnerability reporting gives a private channel with no mailbox to maintain and no address to publish.

## Rules for coders

- Use these exact package names, vendor and namespaces. Do not shorten `OpenTibbStack` to `Ots` in namespaces or package names.
- A new first-party module is named `opentibbstack/module-<name>` with namespace `OpenTibbStack\Modules\<Name>\`. No other module naming is accepted.
- These names are a public contract (`AGENTS.md` section 10). Changing one needs a proposal.
- `SECURITY.md` points at GitHub private vulnerability reporting. Do not invent a security email address.

## Consequences

- Renaming the vendor later would break every dependent app's `composer.json` and every `use` statement, so it would be a major version change.
- Namespaces are long. That is accepted in exchange for no ambiguity with other packages.
- CI is tied to GitHub Actions. Moving host later means rewriting the workflow, but not the full check command, which stays runnable locally on Windows and Ubuntu.

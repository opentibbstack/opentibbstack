# 0001 — Stack, licence and UI

Status: Agreed
Date: 2026-11-15

## Decision

- **Name:** OpenTibbStack (OTS).
- **Purpose:** open-source framework for medical practice software. A fresh start: no UserSpice or LaraSpice code is reused.
- **Licence:** MPL 2.0.
- **Language and framework:** PHP 8.4, Laravel 13.
- **Database:** MySQL 8.4 LTS. No other engine in v1.
- **UI for core admin screens:** Blade, Livewire, Tailwind, Alpine, with OTS's own component set. No Flowbite.
- **Apps built on OTS** may use any front end.
- **Coding styles supported:** MVC and procedural PHP.

## Why

- MPL 2.0 requires changes to framework files to be shared, while apps and modules in their own files can carry any licence.
- Laravel 13 is the current major version, with security fixes until 17 March 2028.
- MySQL is the engine the team already knows how to harden, back up and restore. A database per tenant keeps each one small.
- Owning the components means skins control all markup and no third-party UI kit has to be carried through upgrades.

## Rules for coders

- Every framework source file carries the MPL 2.0 header.
- Do not copy code from UserSpice (GPL v3) or any GPL or AGPL project.
- Do not add database-engine-specific code paths for engines other than MySQL.
- Do not add a UI kit.

## Consequences

- One Laravel major upgrade must be planned every year.
- MySQL-only means features such as PostgreSQL row-level security are not available. Isolation relies on separate databases and separate DB users.

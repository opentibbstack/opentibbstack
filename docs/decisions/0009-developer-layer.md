# 0009 — Developer layer: packaging, pages, modules, API, themes

Status: Agreed
Date: 2026-11-15

## Decision

- **Packaging:** the framework ships as Composer packages plus a thin app skeleton. Apps upgrade with `composer update`. Nobody edits core.
- **MVC:** standard Laravel controllers, models and views.
- **Procedural pages:** files in a `pages/` folder, served through Laravel's pipeline and never reachable directly. They inherit tenant, login, permissions, CSRF protection and audit, and use helper functions instead of raw SQL.
- **Modules:** Composer packages with a manifest, switched on per tenant, usable by any app built on OTS.
- **API:** one versioned, token-based API at framework level, using the same permissions as the UI, with every call audited.
- **Themes:** an optional skin layer built on Blade layouts and Tailwind.
- **Helper scripts:** scaffolding commands that generate a new module or page with the security wiring in place.
- **AI guardrails:** `AGENTS.md`, automated tests for tenant isolation and architecture, and static analysis in CI.

## Why

- Packages keep apps upgradable for years.
- Routing procedural pages through the pipeline gives basic PHP developers the ease of UserSpice without losing any security control.

## Rules for coders

- Follow `AGENTS.md` rules 24 to 26.
- A procedural page declares its permission in its first lines. A page without one is refused.
- Public contracts (interfaces, helpers, events, manifest format, API) are versioned and change only by proposal.
- The API never exposes anything the UI permissions would refuse.

## Consequences

- Two coding styles double the surface that security tests must cover.
- Core must stay small: anything specific to patients, files or AI is a module.

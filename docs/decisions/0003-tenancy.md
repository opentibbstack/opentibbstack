# 0003 — Tenancy

Status: Agreed
Date: 2026-11-15

## Decision

- **Tenants are medical practices.**
- **One database per tenant,** reached through a unique subdomain.
- **A landlord (central) database** holds tenants, identities and other shared data.
- **Each tenant has its own MySQL user,** which can reach only that tenant's database.
- **Package:** spatie/laravel-multitenancy v4.
- **OTS writes and tests its own per-tenant switching** for cache, sessions, queues and file storage.

## Why

- Separate databases give the strongest isolation available on MySQL and allow one tenant to be backed up, restored or exported alone.
- Spatie's package is stable, supports Laravel 13 and provides only the essentials, which fits the goal of a simple architecture.
- stancl/tenancy was rejected: its stable line is v3 and its restructured v4 was not yet stable when this was decided.

## Rules for coders

- Follow `AGENTS.md` rules 5 to 9.
- Tenant resolution happens once, early in the request, from the subdomain. Never from user input such as a form field or header set by the client.
- Reserved subdomains cannot be used as tenant names.
- Every new kind of tenant-scoped resource (a cache store, a disk, a queue) needs a switching task and an isolation test.

## Consequences

- Schema changes run once per tenant, so migrations must be safe to run across many databases and resumable.
- Reports across tenants are not possible with one query. They need the tenant-iteration helper.

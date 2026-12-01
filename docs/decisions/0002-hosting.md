# 0002 — Hosting and infrastructure

Status: Agreed
Date: 2026-11-15

## Decision

- **Operating system:** Ubuntu LTS on self-managed servers.
- **Two servers:** an app server (Nginx, PHP-FPM, Redis) and a database server, joined by a private network.
- **Database server access:** no public access. It accepts connections only from the app server.
- **TLS:** a wildcard certificate covers tenant subdomains.
- **Disk and backups:** encrypted.

## Why

Encryption keys live on the app server. With the database on a separate machine, a compromised SQL server holds only ciphertext.

## Rules for coders

- Never assume the app and database share a machine.
- Never write keys, or anything derived from them, to the database server.
- Deployment and hardening steps are documented, not left to defaults.

## Consequences

- The app server is the one place that must not be breached: it holds the keys and the in-memory search index.
- A separate key server can be added later without changing application code (see 0005).

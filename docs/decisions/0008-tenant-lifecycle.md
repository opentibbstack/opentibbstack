# 0008 — Tenant lifecycle: states, exit and deletion

Status: Agreed
Date: 2026-11-15

## Decision

- **Tenant states:** active, read-only, suspended (offline with a notice page), exited. Data is kept in every state.
- **Non-payment:** the platform admin moves the tenant to read-only first, then to suspended.
- **User suspension:** a user can be blocked centrally or for one tenant.
- **Tenant exit:** lock the tenant read-only, then hand over an encrypted archive containing all data in open formats, all stored files, and a simple offline read-only viewer. The handover is logged.
- **Every module ships its own exporter,** so the archive has no gaps.
- **Deletion:** a manual, two-person, logged step after export and a grace period. No crypto-shredding.

## Why

- Read-only before offline avoids cutting a practice off from patient records without warning.
- A practice that leaves must be able to use its records without OTS.

## Rules for coders

- State changes need a reason and are audited centrally.
- `read-only` is enforced on the server for every write path, not only in the UI.
- A module without an exporter cannot be released.
- No code path deletes a tenant database automatically.

## Consequences

- The offline viewer must be kept working as modules change their data.
- The grace period before deletion is still to be set by Max.

# 0018 — Roles and permissions: no package, built in core

Status: Agreed
Date: 2026-12-14
Affects: 0004

Accepts proposal 0004 (`docs/decisions/proposals/accepted/0004-roles-and-permissions-no-package.md`). Raised by Phase 2 task T0. It answers the consequence line of decision 0004. Phase 2 tasks T3 and T4 cite this file.

## Decision

- No package for roles and permissions. Core builds roles, the permission registry, the gate, copy-from-base and, in Phase 4, field-level deny.
- The cost is accepted: roughly two tenant tables, a code registry, a tenant-scoped resolver and the gate wiring. Core owns the correctness of the resolver and its cache.
- Field-level deny (Phase 4) is built inside the same role model and the same cached resolution, not beside it.
- Whether a role's permission set is a column or a third table is decided in the T4 plan.
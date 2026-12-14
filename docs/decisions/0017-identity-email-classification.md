# 0017 — Classification of the identity email column

Status: Agreed
Date: 2026-12-14
Affects: 0005, 0006

Accepts proposal 0003 (`docs/decisions/proposals/accepted/0003-identity-email-classification.md`). Raised by Phase 2 task T0, ahead of the landlord identities table. This file is what the identities migration docblock points at.

## Decision

- `identities.email` is classified `encrypted + searchable` (tier B). Through Phase 2 it is stored plain, with a unique index on the plaintext. In Phase 3 a new migration re-wraps it onto the platform key and replaces the unique plaintext index with a unique hashed index.
- Decision 0005: a tier B field may ship plain in the phase before the encryption service exists only when an accepted decision records the end state and names the phase that ends the interim. This is case by case, not a general pattern. The tier C list is unchanged.
- Decision 0006: one unique index on plaintext email is allowed through Phase 2 only. No other exception.
- The seven-item Phase 3 migration obligation in the accepted proposal is binding. It is added to Phase 3 deliverable 11 and its dump-scan acceptance check in `MASTERPLAN.md`.
- Until the Phase 3 dump-scan check covers email and passes, a landlord dump lists every account email in clear. No phase after Phase 3 is signed off while that is true.
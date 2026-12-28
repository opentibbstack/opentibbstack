# Decisions

These files record what Max agreed on 15 November 2026. They are read-only for AI coders. To change one, follow `AGENTS.md` section 7.

| File | Topic |
| --- | --- |
| [0001](0001-stack-and-licence.md) | Stack, licence, UI |
| [0002](0002-hosting.md) | Hosting and infrastructure |
| [0003](0003-tenancy.md) | Tenancy |
| [0004](0004-accounts-and-roles.md) | Accounts, roles, access |
| [0005](0005-encryption-and-keys.md) | Encryption and keys |
| [0006](0006-search-on-encrypted-data.md) | Search on encrypted data |
| [0007](0007-audit-and-security-controls.md) | Audit and security controls |
| [0008](0008-tenant-lifecycle.md) | Tenant states, exit, deletion |
| [0009](0009-developer-layer.md) | Packaging, pages, modules, API, themes |
| [0010](0010-file-storage.md) | File storage |
| [0011](0011-patient-index.md) | Patient index, portal, third-party access |
| [0012](0012-ai-module.md) | AI module |
| [0013](0013-package-naming-and-ci.md) | Package naming, CI host, security contact |
| [0014](0014-architecture-layers-and-model-api.md) | Architecture layers, public model API, boundary rules |
| [0015](0015-tenant-name-classification.md) | Classification of the tenant name column |
| [0016](0016-audit-actor-label-and-key-ref.md) | Audit actor labels, and which key wrote an audit row |
| [0017](0017-identity-email-classification.md) | Classification of the identity email column |
| [0018](0018-roles-and-permissions-in-core.md) | Roles and permissions: no package, built in core |
| [0019](0019-tenant-seeding-maintenance-window.md) | Seeding a new tenant's defaults in a second maintenance window |
| [0020](0020-totp-secret-and-the-hmac-boundary.md) | The TOTP secret, and calling HMAC before the encryption service exists |
| [0021](0021-passkeys-webauthn.md) | Passkeys: library, relying party, what is stored |
| [0022](0022-the-guard-boundary-and-the-audit-actor-label.md) | Signing in: the guard boundary and the audit actor label |
| [0023](0023-recovery-codes-and-the-operator-reset.md) | Recovery codes, the credential version, and the operator reset |
| [0024](0024-the-handoff-token.md) | The handoff token from the central host to a practice |
| [0025](0025-practice-names-in-the-picker.md) | Practice names in the practice picker |
| [0026](0026-session-lifetime-and-sign-out-everywhere.md) | Session lifetime, the credential stamp and sign-out everywhere |
| [0027](0027-login-protection.md) | Login protection: waits, and what a refused attempt records |

## Template for a new decision or proposal

```
# NNNN — Title

Status: Proposed | Agreed
Date:
Affects: (decision files)

## Decision
## Why
## Rules for coders
## Consequences
```

# 0004 — Accounts, roles and access

Status: Agreed
Date: 2026-11-15

## Decision

- **Unified identity:** the landlord database holds logins, MFA and which tenants a user belongs to.
- **Per-tenant permissions:** each tenant database holds that user's roles and permissions for that tenant.
- **One user can belong to many tenants,** with access set per tenant.
- **Sign-in:** once on a central domain, then a token hands off to the tenant subdomain.
- **Account types:** platform admin, practice user, patient, third party.
- **Built-in tenant roles:** Doctor, Staff, Tenant Admin.
- **Custom roles:** created by copying a base role and adjusting its permissions.
- **Impersonation:** a platform admin can act as a tenant user. A reason is required, a banner shows, and actions are logged under both identities.
- **Host access:** the host can technically read tenant data. Every platform-admin access is logged.
- **User suspension:** centrally (all tenants) or for one tenant only.
- **MFA:** mandatory for staff, with passkey support.

## Why

- Central identity with per-tenant permissions gives one login and full control per practice.
- Tenant-held keys (host cannot read data) were rejected because they break the central patient database, password resets and background jobs.

## Rules for coders

- Account type decides how someone signs in. Role decides what they can do. Never use one as a shortcut for the other.
- Follow `AGENTS.md` rules 15 to 17.
- The handoff token is single-use, short-lived and bound to one user and one tenant.
- Built-in roles cannot be deleted. Changing a copy never changes the base role.

## Consequences

- The landlord database is a high-value target and gets the same encryption rules as tenant data.
- The package used for roles and permissions is chosen in Phase 2 by proposal. Decided: no package, see decision 0018.

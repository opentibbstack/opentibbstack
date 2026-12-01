# 0007 — Audit and security controls

Status: Agreed
Date: 2026-11-15

## Decision

- **Audit trail:** append-only and hash-chained, so tampering is detectable.
- **Reads are logged** for patient data, not only changes.
- **Each entry records:** user, role, tenant, impersonator if any, IP address, device and browser, session, time, action, record affected, old and new values (encrypted), and the reason where one is required.
- **MFA:** mandatory for staff, with passkey support.
- **Field-level permissions:** a role can be denied specific fields. Example: reception sees demographics but not clinical notes.
- **Break-glass access:** optional per tenant, inside one tenant only. A locum or covering doctor types a reason, gets time-limited access to a restricted file, and the tenant admin is alerted.
- **Security dashboard:** flags weak configuration.
- **Compliance stance:** OTS supplies the technical controls for HIPAA and POPIA. The operator carries the rest, and the documentation says so.

## Why

Medical regulation expects access to patient data to be traceable. A hash chain makes a quiet edit or deletion visible.

## Rules for coders

- Follow `AGENTS.md` rules 18 to 20.
- The application's database user has no update or delete rights on audit tables.
- Old and new values in audit entries are encrypted with the same rules as the source fields.
- Break-glass never crosses tenants.
- Never describe OTS as "HIPAA compliant" or "POPIA compliant" in code, docs or UI text.

## Consequences

- Audit tables grow quickly. Retention and archiving need a later decision.
- Read auditing adds a write to every patient-data read.

# 0012 — AI module

Status: Agreed
Date: 2026-11-15

## Decision

- **Placement:** a separate module behind one framework interface. Nothing AI ships in v1 core. Core only provides the hooks.
- **Uses:** transcription, data analysis, content generation.
- **Base:** Laravel 13's first-party AI SDK.
- **Providers:** swappable, including self-hosted models.
- **Outside providers:** patient data may be sent to outside AI providers. This is toggled per tenant.
- **Permissions:** AI acts with the calling user's permissions and never more.
- **Audit and metering:** every call is audited, and usage is metered per tenant.
- **Human review:** AI output is a draft that a human confirms before it enters a clinical record.

## Why

One interface keeps provider choice open and puts every AI call under the same permission and audit rules as a person.

## Rules for coders

- Apps and modules call the AI interface. They never call a provider directly.
- With the tenant's outside-provider toggle off, no patient data leaves the server.
- AI never writes to a clinical record without a recorded human confirmation.
- Prompts and responses that contain patient data follow the encryption and logging rules in `AGENTS.md` rules 10 to 12.

## Consequences

- Sending patient data to an outside provider is a disclosure to a third party. The legal check is Max's to obtain before this module is built.
- Whether the toggle starts off or on for a new tenant is still to be decided.

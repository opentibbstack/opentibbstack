# 0010 — File storage

Status: Agreed
Date: 2026-11-15

## Decision

- **Storage type:** S3-compatible object storage.
- **Layout:** per-practice and per-patient folders.
- **Encryption:** files are encrypted with the tenant key before storage.
- **Access:** files are served only through the application, with a permission check and an audit entry.
- **Exit:** stored files are included in the tenant exit archive.
- **Placement:** file storage is a module, not part of core.

## Why

Encrypting before upload means the storage provider, or anyone who reaches the bucket, holds only ciphertext.

## Rules for coders

- No public buckets, public objects or long-lived links.
- Stored object names contain no personal data.
- Tenant A's code path can never build a path into tenant B's folder.

## Consequences

- Files cannot be served straight from storage or a CDN. Every download passes through the app.
- The storage provider and its location are an operator choice and are not fixed by OTS.

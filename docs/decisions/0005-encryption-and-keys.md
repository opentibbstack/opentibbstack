# 0005 — Encryption and keys

Status: Agreed
Date: 2026-11-15

## Decision

Four layers protect the data:

1. **Prevent the hack:** the DB server accepts only the app server, and each tenant has its own DB login.
2. **Encrypt the disk and backups.**
3. **Encrypt personal and clinical fields in the application,** with keys kept off the DB server.
4. **Keep the name search index in the app server's memory,** never in the database (see 0006).

Field tiers:

| Tier | Fields | Treatment |
| --- | --- | --- |
| A | Clinical notes, diagnoses, uploaded files | Encrypted, not searchable |
| B | ID number, email, phone, medical aid number, names, date of birth | Encrypted, with a hashed index for exact-match search |
| C | Record IDs, links between tables, service dates, amounts, status flags | Plain |

Keys:

- **Secure by default:** a field is encrypted unless a developer marks it plain.
- **One key per tenant,** wrapped by a master key on the app server outside the web root.
- **A platform key** for central data.
- **Keys are versioned** so they can be rotated.
- **Keys are backed up separately from the data.**
- **No crypto-shredding.** Deleting a key is never used as a way to delete data.
- **A separate key server** can plug in later.

## Why

- Disk-level encryption alone does not protect against a compromised SQL login. Application-level encryption does.
- Encrypting everything was rejected: it removes sorting, date ranges and SQL reporting, and is slow on large data.
- Crypto-shredding was rejected because one mistaken deletion would destroy a practice's records.

## What this does not protect against

- SQL injection through the application, because the application decrypts for whoever is asking.
- A breach of the app server, which holds the keys.

Safe queries, access control and server hardening cover these.

## Rules for coders

- Follow `AGENTS.md` rules 10 to 14.
- Tier C is a closed list of field kinds. Adding a new kind of plain field needs a proposal.
- The encryption service is the only code that touches keys.

## Consequences

- Encrypted fields cannot be sorted, range-queried or pattern-matched in SQL.
- Losing the master key and its backup loses all data. The key backup drill in Phase 3 is mandatory.
- The field-encryption library is chosen in Phase 3 by proposal.

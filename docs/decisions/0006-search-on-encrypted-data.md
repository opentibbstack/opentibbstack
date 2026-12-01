# 0006 — Search on encrypted data

Status: Agreed
Date: 2026-11-15

## Decision

- **Exact-match search** uses a hashed index stored beside the encrypted field. It covers ID number, email, phone, medical aid number, date of birth and similar fields.
- **Partial name search** runs in the app server's memory: the tenant's names are decrypted into RAM and searched there. The index is rebuilt when data changes.
- **No "starts with" index** is stored in the database.
- **Scale assumption:** up to 100,000 patients per tenant.
- **Fallback:** if the in-memory search is too slow at that size, a search service on the app server replaces it.

## Why

A prefix index in the database would leak the first letters of names to anyone holding the database. Searching in memory on the app server gives full partial search with nothing readable in the database.

## Rules for coders

- Never store readable or partially readable names in the database, a cache on another server, or on disk.
- The hashed index uses a keyed hash with a key separate from the encryption key.
- Do not put a hashed index on a field with very few possible values without a proposal, because it reveals how common each value is.
- The in-memory index is per tenant and never shared.

## Consequences

- Search speed depends on tenant size and must be benchmarked in Phase 3.
- The app server holds decrypted names in memory, which is the same trust boundary as the keys.

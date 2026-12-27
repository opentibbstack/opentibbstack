# 0025 — Practice names in the practice picker

Status: Agreed
Date: 2026-12-27
Affects: 0024 (section 8, one bullet). Relies on 0015, which it does not change.

Raised by Phase 2 task T11, the practice picker (MASTERPLAN Phase 2 deliverable 4). Task T10 gave the central `/account` page a list of subdomains; the open question was whether that list may show `tenants.name`. Max chose between three options on 2026-12-27: names for staff only, names for everybody, or subdomains only.

## Decision

- **Every signed-in person sees the names of their own practices in the picker**, patients included, with the subdomain as secondary text beside each name.
- **Only the signed-in identity's own memberships are listed.** Nobody else's practice is named, by name or by subdomain.
- **The list carries no practice state**, and a refusal does not say which entry was refused or why (decision 0024 section 8).
- **The name appears on this page only**, which includes the two handoff refusals, because they re-render it. The handoff page, the practice landing page and every redirect name no practice.
- **The page and both refusals send `Cache-Control: no-store`**, because they carry personal data.
- **The list is sorted in PHP**, by name without regard to case and then by subdomain.
- **A single membership still renders the list.** "Leave this practice" returns to `/account`, so an automatic entry would send the person straight back in.
- **This replaces one sentence of decision 0024 section 8**, "Each entry is named by subdomain and never by `tenants.name`", and nothing else there.

## Why

- **People know their practices by name.** Two similar subdomains are easy to confuse, and opening the wrong practice is a real mistake on a platform holding medical records.
- **Decision 0015 does not forbid it.** It classifies the column as encrypted, because a solo practice is very often named after its practitioner, and it keeps the name out of logs, exception messages, URLs, cache keys, queue payloads, analytics events and committed fixtures. A page shown to an account that holds the membership is none of those.
- **What it costs, accepted by Max:** somebody who can see a patient's screen can read the names of the practices that patient belongs to, and a name can say what kind of practice it is. Names for staff only would have avoided that and was not chosen.

## Rules for coders

- Show a practice name only to an identity that holds a membership of that practice, and only in the picker. Another page that shows one needs its own decision.
- Keep decision 0015's rules for the name everywhere else, unchanged. Do not add an index or an `ORDER BY` on it.
- Build the page and its refusals through `App\Http\Controllers\Auth\AccountPage::accountResponse()`, so that neither can lose the `no-store` header.
- Escape the name through Blade. It is a value an operator typed.
- Treat the list as a convenience and never as access control: `HandsOffToTenant::start()` decides (AGENTS.md rules 16 and 17).

## Consequences

- From Phase 3 on, the page decrypts one name per membership on each view. MASTERPLAN carries what Phase 3 has to check.
- Patients cannot sign in yet, so nobody but practice users and platform admins meets this page before Phase 9. The picker reads no account type, so nothing here has to change then.
- The sort ignores case for unaccented letters only, so a name that begins with an accented letter sorts after the others.

## History

- 2026-12-27 — Max chose names for everybody, patients included. Built by task T11.

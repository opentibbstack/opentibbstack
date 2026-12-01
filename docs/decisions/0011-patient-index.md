# 0011 — Patient index, patient portal and third-party access

Status: Agreed
Date: 2026-11-15

## Decision

- **Placement:** a first-party module on top of core, not part of core.
- **Central patient database:** holds demographics, contact details and medical aid membership. Nothing clinical or billing.
- **A patient can be linked to several tenants.**
- **UID:** every patient gets a generated UID, which is the central key. Format: nine characters in three groups, such as `K7M-4XQ-2P9`, with no look-alike characters, random, and a check digit as the last character.
- **ID number and passport number:** attributes that can be added later.
- **File number:** unique per patient per practice. Each practice sets its format. Manual entry is allowed.
- **Versioning:** the central record keeps every version and is never overwritten. Each tenant keeps its own copy and the version it holds.
- **Practice edits:** create a new central version. Other linked practices see "update available", review field by field and accept.
- **Patient edits in the portal:** create a new central version. Linked practices review and accept.
- **Portal login:** a patient can be linked to a user login for the patient portal.
- **Encryption:** central data uses a platform key. Tenant copies use the tenant key.
- **Patient notification:** SMS or email when a practice creates a file, with a dispute option in the portal.
- **Access log for patients:** the portal shows which practices viewed or changed their details.
- **Abuse alerts:** flag staff who create then delete files, or who trigger many matches.
- **Merge tool:** an audited merge for a person registered twice.
- **Data model:** aligned with FHIR.

Pull-through flow:

1. Reception cannot search the central database.
2. While creating a new patient, staff enter the ID or passport number and the surname.
3. If both match a central record, the screen says only that details are on file. It never names other practices.
4. Staff create the file. Only then can they view the central details and choose what to bring in.
5. Creation is logged against the staff member.

Third-party access:

- A patient invites a third party, who registers as a user and is linked.
- Each practice sets what its patients may share.
- Within that, the patient chooses what the third party sees and for how long, and can delink at any time.
- Platform admins can view and remove links.
- All access is logged.

## Why

Practices avoid re-capturing details, and the patient stays informed and in control. An up-front consent code at the front desk was rejected as too much friction, so notification and logging replace it.

## Known limit

Anyone who can create a patient file can learn that a person is a patient somewhere on the platform. Logging and patient notification deter this but cannot prevent it.

## Rules for coders

- No screen, endpoint or helper may search or list the central database.
- No central detail is sent to the browser before the tenant's patient file exists.
- One practice's change never alters another practice's copy without that practice accepting it.
- Clinical data never enters the central database.

## Consequences

- The legal basis under POPIA for sharing demographics between practices must be confirmed by Max before this module is built.
- What a third party can see of practice-held data depends on each practice's sharing settings, so those settings are part of this module.

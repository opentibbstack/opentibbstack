# Security policy

OpenTibbStack (OTS) is a framework for medical practice software. It handles patient data, so security reports get priority over feature work.

## Reporting a vulnerability

Report privately through GitHub private vulnerability reporting:

**<https://github.com/opentibbstack/opentibbstack/security/advisories/new>**

You can also reach the same form from the repository's **Security** tab → **Report a vulnerability**.

Private vulnerability reporting is available once the repository is public. Until then, the form is reachable only by people with access to the repository.

There is no security email address, and there will not be one. GitHub private vulnerability reporting is the only channel (decision `docs/decisions/0013-package-naming-and-ci.md`). Do not report vulnerabilities in public issues, pull requests or discussions.

### What to include

- The version, commit or tag you tested.
- Affected package: `opentibbstack/core`, `opentibbstack/ui`, a module, or the skeleton.
- What an attacker can do, and the steps to reproduce it.
- Whether it crosses a tenant boundary, exposes keys, or exposes personal or clinical data.

### Never include real patient data

Use fake data in reports, logs and proof-of-concept code. If a report would need real patient data to be understood, say so and describe the shape of the data instead.

## Our response

- **Acknowledgement:** within 5 working days of your report.
- **First assessment:** within 15 working days — whether we confirm the issue, our view of its severity, and the planned next step.
- **Fix and disclosure:** we agree the disclosure timing with you. The advisory credits you unless you ask otherwise.

## Supported versions

Security fixes are released for the current and the previous minor version of each package. Older minors get nothing, so upgrade to a supported minor before reporting a problem you found on an old one.

| Version | Security fixes |
| --- | --- |
| Current minor | Yes |
| Previous minor | Yes |
| Anything older | No |

Public contracts change only in a major version, and a contract is marked deprecated for at least one minor release before it is removed, so moving to a supported minor is a small step.

OTS v1 runs on Laravel 13, which receives upstream security fixes until **17 March 2028**. One Laravel major upgrade is planned per year.

## Scope

In scope: the code in this repository — `packages/core`, `packages/ui`, `packages/modules` and `skeleton`. Tenant isolation, access control, encryption and key handling, audit integrity and personal-data leakage are the areas we care about most.

Out of scope: vulnerabilities in third-party dependencies (report those upstream, and tell us if OTS makes them worse), and the configuration of any individual deployment that is not run by us.

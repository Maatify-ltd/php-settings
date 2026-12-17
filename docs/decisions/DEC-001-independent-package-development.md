# DEC-001 — Independent-Package Development Under the External Standards Only

- **Decision ID:** `DEC-001`
- **Title:** Independent-Package Development Under the External Standards Only
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Package development authority / Extraction-Complete artifact / Isolation Gate
- **Canonical Contract / Current Owner:** [`docs/php-engineering-standards/STANDARDS_MANIFEST.md`](../php-engineering-standards/STANDARDS_MANIFEST.md); [`composer.json`](../../composer.json)
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The Settings module was developed inside a Host repository whose local module standards differ from the external Maatify engineering standards. The Owner had to decide which rules govern the module while it is prepared for separation as a standalone library.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> المكتبه لازم تلتزم بمعياريه التيستات والـ CI والكومبوسر وكل المستندات حرفياً.
> المفروض انك بتشتغل جوا المجلد كانه باكدة مستقله وبتوفق عليها المشروع المستهلك.

### English Translation

> The library must follow the testing, CI, Composer and documentation standards literally.
> Work happens inside the module directory as if it were an independent package; the consuming project is adapted to it afterwards.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- «احنا اول ما تكون جاهزه هنصدر ونفصلها من المشروع.» (We will release and separate it from the project as soon as it is ready.)

### Evidence in the pinned standards and the repository

- `COMPOSER_PACKAGE_PROFILE.md` (pinned): the profile is activated on a scope that represents a Composer library, so the library is verified as a library.
- `TESTING_STANDARD.md` §3.4: a reusable package needs a reproducible Consumer Verification Harness that consumes the artifact as an external consumer, not as part of the Host.
- `CI_WORKFLOW_STANDARD.md` §2.1: every gate has a local invocation with the same verification contract as CI.
- Repository: `Modules/Settings/scripts/verify-consumer.sh` and the Isolation Gate described in the umbrella pull request implement that independence for this package.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- Only the external `php-engineering-standards` govern the package; the Host-local module standards do not.
- The package is built and verified without any Host file (Isolation Gate): its own `composer install`, tests and static analysis from a copy outside the Host.
- The Host is adapted to the package, never the other way round.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

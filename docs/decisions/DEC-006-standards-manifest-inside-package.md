# DEC-006 — Standards Manifest and Pinned Standards Live Inside the Package

- **Decision ID:** `DEC-006`
- **Title:** Standards Manifest and Pinned Standards Live Inside the Package
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Standards adoption record
- **Canonical Contract / Current Owner:** [`docs/php-engineering-standards/STANDARDS_MANIFEST.md`](../php-engineering-standards/STANDARDS_MANIFEST.md)
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The Owner decided whether the package carries its own standards adoption record, as the reference package does, or relies on the Host.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> نعم، داخل الحزمة.

### English Translation

> Yes, inside the package.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- The Owner stated no rationale beyond the choice itself, other than referring to the reference package `Maatify-ltd/php-product`, which carries its own manifest.

### Evidence in the pinned standards and the repository

- `STANDARDS_ADOPTION_STANDARD_AR.md` §9: every consuming repository keeps `docs/php-engineering-standards/STANDARDS_MANIFEST.md`; §8 defines the local layout.
- Repository: the reference package `Maatify-ltd/php-product` carries the same layout.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- The package root carries its own `STANDARDS_MANIFEST.md` and the pinned applicable standards, adopted at an exact upstream commit.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

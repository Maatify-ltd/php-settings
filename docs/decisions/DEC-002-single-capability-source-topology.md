# DEC-002 — Single Capability Source Topology With Management and Consumer Responsibilities

- **Decision ID:** `DEC-002`
- **Title:** Single Capability Source Topology With Management and Consumer Responsibilities
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Source topology / public API shape
- **Canonical Contract / Current Owner:** [`SETTINGS_PACKAGE_REFERENCE.md`](../../SETTINGS_PACKAGE_REFERENCE.md); `src/`
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The inherited layout used `Admin/`, `Shared/` and `Bootstrap/` roots that the package building standard does not allow for new code. The Owner chose between recording a deferred obligation and restructuring before the first stable release.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> نعيد الهيكلة الآن.

### English Translation

> Restructure now.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- The Owner stated no rationale beyond the choice itself.

### Evidence in the pinned standards and the repository

- `PACKAGE_BUILDING_STANDARD.md` §5, “New or Pre-Stable Packages”: a package that has not reached its first Stable release must remediate a non-compliant `src/` topology before that release, and no legacy compatibility exception may be created from a structure that was never published. The package has no published release, so deferring the restructuring was not an available option.
- `PACKAGE_BUILDING_STANDARD.md` §5 “Management and Consumer Use Cases” and §15: when management and consumption are distinct use cases, the package exposes a Management API and a Consumer API with separate contracts.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- The source topology is a Single Capability with distinct Management and Consumer responsibilities; DTOs, enums, exceptions and repositories are shared.
- Type names follow the standard suffixes (`Interface`, `Enum`, `DTO`, `Exception`); exceptions come from `maatify/exceptions`.
- No container or framework binding ships in the package.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

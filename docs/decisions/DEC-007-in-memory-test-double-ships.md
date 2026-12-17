# DEC-007 — The In-Memory Test Double Ships With the Package

- **Decision ID:** `DEC-007`
- **Title:** The In-Memory Test Double Ships With the Package
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Public testing surface
- **Canonical Contract / Current Owner:** `src/Testing/`; [`README.md`](../../README.md)
- **Supersedes:** None
- **Superseded By:** None

---

## Context

Host tests used a local helper to build a `SettingValueService` over in-memory rows. The Owner decided where that helper lives.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> يُشحن مع الحزمة.

### English Translation

> It ships with the package.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- The Owner stated no rationale beyond the choice itself.

### Evidence in the pinned standards and the repository

- Repository: before the extraction work the helper lived in the Host test tree and was imported by 14 Host test files (rewired in pull request `Maatify/athar-platform#924`); every consumer of the package would otherwise have to write its own double.
- `TESTING_STANDARD.md` §3.6: test doubles target contracts and replaceable boundaries; the shipped double targets `SettingQueryRepositoryInterface` and does not weaken the `final` production classes.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- `Maatify\Settings\Testing\InMemorySettingValueService` and `InMemorySettingQueryRepository` are part of the package; they are documented as test support, not a runtime component.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

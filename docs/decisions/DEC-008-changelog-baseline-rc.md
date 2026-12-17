# DEC-008 — Changelog Baseline Is the 1.0.0 Release-Candidate Series

- **Decision ID:** `DEC-008`
- **Title:** Changelog Baseline Is the 1.0.0 Release-Candidate Series
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Release identity / changelog baseline
- **Canonical Contract / Current Owner:** [`CHANGELOG.md`](../../CHANGELOG.md)
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The package has no published release. The Owner chose the baseline for its release history.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> rc لـ 1.0.0.

### English Translation

> An rc of 1.0.0.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- The Owner stated no rationale beyond the choice itself.

### Evidence in the pinned standards and the repository

- `LIBRARY_PRESENTATION_STANDARD.md` §14.1: the first Stable release follows Development, then a SemVer RC, then the Consumer Verification Harness and Real Host Validation in two or more independent hosts; an RC target such as `1.0.0-rc.1` may be prepared before publication.
- `LIBRARY_PRESENTATION_STANDARD.md` §15: a prepared, unpublished target section uses its exact SemVer version, carries no date and no release link.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- The first prepared release target is the SemVer pre-release series `1.0.0-rc.N` of the intended `1.0.0`; nothing is presented as published until it is externally resolvable.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

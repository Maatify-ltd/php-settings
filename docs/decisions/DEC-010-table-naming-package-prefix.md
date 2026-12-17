# DEC-010 — Table Naming Follows the Package Prefix and Is Closed Inside the Identity Work Unit

- **Decision ID:** `DEC-010`
- **Title:** Table Naming Follows the Package Prefix and Is Closed Inside the Identity Work Unit
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Schema identity
- **Canonical Contract / Current Owner:** [`schema/settings.sql`](../../schema/settings.sql)
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The package table was named `settings`, which does not follow the package table prefix rule `maa_{package_short_name}_`. The Owner decided when to rename it.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> في الـW1 نفسها.

### English Translation

> In W1 itself.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- The Owner stated no rationale beyond the timing («في الـW1 نفسها»: in W1 itself).

### Evidence in the pinned standards and the repository

- `PACKAGE_BUILDING_STANDARD.md` §6: the table prefix is `maa_{package_short_name}_`; the table `maa_settings_settings` follows it.
- Repository: closing the rename inside the identity work unit kept the schema, the Host snapshots and their parity guard in one change (pull request `Maatify/athar-platform#922`).

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- The table is `maa_settings_settings` with `uq_maa_settings_settings_setting_key` and `idx_maa_settings_settings_is_admin_editable`; the rename was closed in the identity work unit, with a Host migration that is rolled out with the new application.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

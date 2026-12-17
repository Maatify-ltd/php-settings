# DEC-009 — The Package Is Host-Neutral and Ships No Project Seeds

- **Decision ID:** `DEC-009`
- **Title:** The Package Is Host-Neutral and Ships No Project Seeds
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Package boundary / seed data
- **Canonical Contract / Current Owner:** [`schema/settings.sql`](../../schema/settings.sql); [`README.md`](../../README.md) Seed Data
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The inherited schema file inserted project-specific setting keys. The Owner ruled on what the package may know about its consumer.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> بص انت مينفعش تخلي المكتبه تعرف المشروع او تشتغل تحته.
> المكتبه متعرفش seed الا لو معلومات طبيعي تكون في اي نظام هيشتغل معاها.

### English Translation

> You cannot make the library know the project or work under it.
> The library knows no seed unless it is information that would naturally exist in any system that uses it.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- «بص انت مينفعش تخلي المكتبه تعرف المشروع او تشتغل تحته.» (You cannot make the library know the project or work under it.)
- «المكتبه متعرفش seed الا لو معلومات طبيعي تكون في اي نظام هيشتغل معاها.» (The library knows no seed unless it is information that would naturally exist in any system that uses it.)

### Evidence in the pinned standards and the repository

- `PACKAGE_BUILDING_STANDARD.md` §18: Composer packages must not require host-specific bindings; §6: no foreign keys or joins to Host tables.
- Repository: the project-specific keys moved to the Host seeder `database/seeders/014-base-settings.sql` in pull request `Maatify/athar-platform#922`, and `schema/settings.sql` carries none.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- `schema/settings.sql` ships no seed rows; the consuming application owns its keys and inserts its own rows.
- Project-specific keys live in the Host, not in the package.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

# DEC-003 — Maatify Proprietary License With Free Authorization on Request

- **Decision ID:** `DEC-003`
- **Title:** Maatify Proprietary License With Free Authorization on Request
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** License / legal presentation
- **Canonical Contract / Current Owner:** [`LICENSE`](../../LICENSE); [`composer.json`](../../composer.json) `license`
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The package needed a license. The Owner chose the model used by the reference package `Maatify-ltd/php-product`.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> Proprietary ولكن هيتم التوضيح ان ممكن الحصل على رخصه مجانيه زي اللي في https://github.com/Maatify-ltd/php-product

### English Translation

> Proprietary, with the clarification that a free license can be obtained, as in https://github.com/Maatify-ltd/php-product.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- The Owner stated no rationale beyond the choice itself, other than referring to the license model of `Maatify-ltd/php-product`.

### Evidence in the pinned standards and the repository

- `LIBRARY_PRESENTATION_STANDARD.md` §25: for new Maatify-owned PHP libraries the default is the Maatify Proprietary License with written authorization available at no charge; a different license needs an explicit Owner decision, which was not taken.
- `COMPOSER_PACKAGE_STANDARD.md` §10.4 (6.1.0): the Composer `proprietary` identifier is explicitly allowed.
- Repository: the root `LICENSE` is byte-identical to the one of the reference package `Maatify-ltd/php-product` at the time of adoption.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- `composer.json` declares `proprietary`; the root `LICENSE` carries the Maatify Proprietary License terms of the reference package.
- The README states that written authorization is required and available free of charge.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

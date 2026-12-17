# DEC-004 — PHP Constraint Follows the Composer Package Standard Literally

- **Decision ID:** `DEC-004`
- **Title:** PHP Constraint Follows the Composer Package Standard Literally
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** PHP platform contract
- **Canonical Contract / Current Owner:** [`composer.json`](../../composer.json) `require.php`; [COMPOSER_PACKAGE_STANDARD.md](../php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md) §15.1
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The Host-local standard and the external Composer Package Standard disagree on the PHP constraint.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> التزم باللي الاستادرد بيقوله متشتغلش مع الاستاندرد المحلي.

### English Translation

> Follow what the standard says; do not work with the local standard.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- «متشتغلش مع الاستاندرد المحلي.» (Do not work with the local standard.) The Owner gave no further reason.

### Evidence in the pinned standards and the repository

- `COMPOSER_PACKAGE_STANDARD.md` §15.1 and §15.1.1: a new package's `require.php` must exclude, per supported minor, every patch below the security floor (8.4.27, 8.5.12) and any minor without a floor.
- `CI_WORKFLOW_STANDARD.md` §7.1: CI must verify the installed patch and prove the constraint boundary deterministically.

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- `require.php` admits, per supported minor, only patches at or above the security floor (8.4.27, 8.5.12) and no other minor.
- CI proves the boundary with `composer verify:php-constraint` and the installed patch with `composer verify:php-floor`.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

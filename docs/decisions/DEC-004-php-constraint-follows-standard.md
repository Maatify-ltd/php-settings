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

---

## Reconciliation Note (2026-12-17)

The Owner-approved decision above (**«التزم باللي الاستادرد بيقوله متشتغلش مع الاستاندرد المحلي.»**) remains `ACTIVE` and unchanged in intent: `composer.json` follows the central Maatify standard literally rather than a Host-local standard.

At the time `DEC-004` was recorded (`2026-11-14`), the earlier central Composer Package Standard required encoding per-minor security patch floors (`8.4.27`, `8.5.12`) directly in `require.php`. Following the reviewed Standards Upgrade recorded in [`STANDARDS_MANIFEST.md`](../php-engineering-standards/STANDARDS_MANIFEST.md) (upstream commit `8e44983ec6bdb63f53769f79ce137a1c530cad61`), the current pinned central standards (`std-composer-package` `11.0.0` §15.1, `std-php-runtime-security` `1.0.0` §2, and `std-ci-workflow` `10.2.0` §7.1) separate public technical compatibility from interpreter security patch floors:

- `composer.json` `require.php` declares the technical PHP compatibility constraint `^8.4` (with `config.platform.php` set to `8.4.0` and PHPStan `phpVersion: 80400`).
- Canonical security patch floors (`8.4.28`, `8.5.13`) and reviewed Stable branch evidence (`8.6.0`) are enforced fail-closed by `scripts/verify-php-floor.php` before Composer installation and package checks, without narrowing `require.php`.

The historical rationale and consequences above are preserved verbatim as the point-in-time record of the 2026-11-14 adoption state.

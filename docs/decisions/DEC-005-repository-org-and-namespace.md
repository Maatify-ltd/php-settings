# DEC-005 — Repository on the Maatify-ltd Organization, PHP Namespace Stays Maatify

- **Decision ID:** `DEC-005`
- **Title:** Repository on the Maatify-ltd Organization, PHP Namespace Stays Maatify
- **Status:** `ACTIVE`
- **Date:** `2026-11-14`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Repository identity / namespace
- **Canonical Contract / Current Owner:** [`composer.json`](../../composer.json) `name`, `homepage`, `autoload`
- **Supersedes:** None
- **Superseded By:** None

---

## Context

The package will be released from the `Maatify-ltd` GitHub organization while existing code already uses the `Maatify\Settings\` namespace.

---

## Decision

The Owner approved the following decision in the working session of 2026-11-14. The extraction umbrella pull request `Maatify/athar-platform#921` summarizes it; the wording below is confirmed under Owner Confirmation.

### Owner-Approved Source Text (Arabic Original)

> ملاحظه المكتبه هتترفع على Maatify-ltd لكن النيم سبيس عادي Maatify.

### English Translation

> Note: the library will be published under Maatify-ltd, but the namespace stays Maatify as usual.

### Owner Confirmation

On 2026-11-14, in the working session where this package is prepared (the session in which the review of pull request `Maatify/athar-platform#930` raised this point), the Owner was asked to confirm explicitly that the Arabic text above is the Owner's own wording and to approve recording this decision as a new `ACTIVE` decision dated 2026-11-14. The Owner answered **«نعم، أؤكد وأعتمد»**. This record is therefore a new recording made with the Owner's explicit confirmation under `DECISION_GOVERNANCE_STANDARD_AR.md`; it is not a historical backfill under its §13, and it makes no claim about when or how the decision was first discussed. The working-session conversation is the only source of the wording and is not independently archived in this repository.

---

## Rationale

### Stated by the Owner

- The Owner stated no rationale beyond the choice itself.

### Evidence in the pinned standards and the repository

- `COMPOSER_PACKAGE_STANDARD.md` §7.1: the Composer vendor MUST be `maatify`, so the package name `maatify/php-settings` does not depend on which GitHub organization hosts the repository.
- Repository: 44 Host PHP files outside the package reference the `Maatify\Settings\` namespace; keeping the namespace avoids changing all of them (count taken at the time of recording).

This rationale contains only what the Owner stated and facts that can be verified in the files named above; where the Owner stated no reason, none is supplied.

---

## Consequences

- Package `maatify/php-settings`; repository URLs point to `Maatify-ltd/php-settings`; the PHP namespace remains `Maatify\Settings\`.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication, version numbers or any other concern, and it does not change a runtime contract by itself.

# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `d3dd98b8d82c8bcdd65614fe4ed80853bdcdcc73`
- **Adoption Date:** `2026-11-14`
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below are copied from the exact Adoption Commit recorded above.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.0.1`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `4.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `3.0.0`

No Operational Assets are adopted (`Pinned Operational Assets Set` is absent), which is a valid state under the Standards Adoption Standard.

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md)

### Activation 2: `repository-governance`

- **Profile Version:** `3.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md)

## Resolved Applicable Standards Set

These are the final Stage 2 applicable standards for the two activations at `/`. Candidate standards excluded by their canonical applicability are not listed here.

| Standard ID | Version | Local path | Resolution provenance |
|---|---:|---|---|
| `std-package-building` | `4.0.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | Direct requirement of `composer-package` at `/`; standalone Composer package |
| `std-composer-package` | `6.1.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package root is the Composer package root |
| `std-ci-workflow` | `6.0.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | Direct requirement of `composer-package` at `/`; package CI scope |
| `std-library-presentation` | `6.0.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | Direct requirement of `composer-package` at `/`; standalone reusable package presentation scope |
| `std-testing` | `3.0.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | Direct requirement of `composer-package` at `/`; package testing scope |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package owns manually maintained PHP source |
| `std-php-coding-style` | `1.0.1` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | Direct requirement of `composer-package` at `/`; the package owns manually maintained PHP code |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | Direct requirement of both active profiles; the package owns durable documentation and governance records |
| `std-decision-governance` | `1.0.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | Direct requirement of `repository-governance` at `/` |
| `std-ai-collaboration-workflow` | `13.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | Direct requirement of `repository-governance` at `/` |
| `std-github-phase-stack-workflow` | `5.0.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | Direct requirement of `repository-governance` at `/` |

## Resolution Summary

Stage 1 resolved the two active Profiles at the pinned Adoption Commit. Neither extends another. `composer-package @ /` contributes nine direct candidates and `repository-governance @ /` contributes four; `std-documentation-lifecycle` is shared, yielding 12 unique candidates.

| Candidate Standard | Activation(s) | Stage 2 result |
|---|---|---|
| `std-package-building` | `composer-package @ /` | Applicable; standalone package repository. |
| `std-composer-package` | `composer-package @ /` | Applicable; the package root is a Composer package. |
| `std-ci-workflow` | `composer-package @ /` | Applicable; package CI scope. |
| `std-library-presentation` | `composer-package @ /` | Applicable; standalone reusable package presentation scope. |
| `std-testing` | `composer-package @ /` | Applicable; package testing scope. |
| `std-external-provider-verification` | `composer-package @ /` | Excluded; the package owns no provider-specific contract. |
| `std-documentation-lifecycle` | both activations | Applicable; the package owns durable documentation and governance records. |
| `std-php-source-documentation` | `composer-package @ /` | Applicable; the package owns manually maintained PHP source. |
| `std-php-coding-style` | `composer-package @ /` | Applicable; the package owns manually maintained PHP code. |
| `std-ai-collaboration-workflow` | `repository-governance @ /` | Applicable; direct governance requirement. |
| `std-github-phase-stack-workflow` | `repository-governance @ /` | Applicable; direct governance requirement. |
| `std-decision-governance` | `repository-governance @ /` | Applicable; direct governance requirement. |

The conditional persistence, SQL, PDO, schema and database-test requirements owned by Package Building are active: the package owns SQL persistence on MySQL/MariaDB through direct PDO (`schema/settings.sql`). They remain conditional requirements inside already-applicable Standards and are not additional candidate Standards. Their activation brings the persistence-conditioned obligations of the other applicable Standards into scope: real-service Integration verification and Docker Compose provisioning under `std-ci-workflow`, persistence and schema/install Integration coverage under `std-testing`, and database-support claims under `std-composer-package` and `std-library-presentation`.

Per the Adoption Standard §16.1, the independent diagnostics are `composer-package @ /` — `Resolution Status: VALID`, `Exception State: NONE`; and `repository-governance @ /` — `Resolution Status: VALID`, `Exception State: NONE`. Their pinned inputs are the Control Set recorded above and the package-root facts used by Stage 2. The first activation resolves eight applicable candidates and deterministically excludes one; the second resolves its four applicable candidates, including the shared Documentation Lifecycle Standard. Neither has a deviation or an unresolved adoption decision.

**Local reference closure.** Every relative link inside the pinned files resolves within the pinned set, with two documented non-findings: (1) `COMPOSER_PACKAGE_PROFILE.md` links to `std-external-provider-verification`, the one Candidate excluded at Stage 2, which therefore is not pinned; (2) `LIBRARY_PRESENTATION_STANDARD.md` contains template placeholders (`{REPOSITORY_URL}`, `{DISTRIBUTION_URL}`) and example links to the consuming package's own `README.md`, `CHANGELOG.md`, `LICENSE` and `composer.json`, which are not links into the standards set.

**Frozen Profile Version Baseline.** The pinned Profile files are content-identical to the baseline recorded by `Maatify-ltd/php-product` (`docs/php-engineering-standards/STANDARDS_MANIFEST.md`): the Git blob of `COMPOSER_PACKAGE_PROFILE.md` is `9c7bf1952372c59d50bb62daa03ce45729d1ebc4` (`composer-package` `4.0.0`) and the blob of `REPOSITORY_GOVERNANCE_PROFILE.md` is `ef7e13313e804cb6f02785dbff667b58119176b1` (`repository-governance` `3.0.0`), both verified against the exact Adoption Commit. No Profile version bump is required.

The overall `Resolution Status` follows §16.2: both independent Activation/Scope results are `VALID`, with no unresolved adoption decision, structural failure or exception, so the aggregate result is `VALID`.

## Related Records

- Durable engineering decisions: [Decision Index](../decisions/DECISIONS_INDEX.md).
- Verification entry points of this package: [README — Development](../../README.md#development).

# Decision Index

## Discovery Status

This index is the current discovery surface for durable engineering decisions of this package. Local Owner decisions `DEC-001` to `DEC-010` are recorded and indexed with status `ACTIVE`. They record the Owner decisions taken while the module was prepared for separation as a standalone library.

## Decisions

| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |
|---|---|---|---|---|---|---|---|
| DEC-001 | Independent-Package Development Under the External Standards Only | ACTIVE | Package development authority / Extraction-Complete artifact / Isolation Gate | [DEC-001-independent-package-development.md](DEC-001-independent-package-development.md) | [`docs/php-engineering-standards/STANDARDS_MANIFEST.md`](../php-engineering-standards/STANDARDS_MANIFEST.md); [`composer.json`](../../composer.json) | None | None |
| DEC-002 | Single Capability Source Topology With Management and Consumer Responsibilities | ACTIVE | Source topology / public API shape | [DEC-002-single-capability-source-topology.md](DEC-002-single-capability-source-topology.md) | [`SETTINGS_PACKAGE_REFERENCE.md`](../../SETTINGS_PACKAGE_REFERENCE.md); `src/` | None | None |
| DEC-003 | Maatify Proprietary License With Free Authorization on Request | ACTIVE | License / legal presentation | [DEC-003-proprietary-license-free-authorization.md](DEC-003-proprietary-license-free-authorization.md) | [`LICENSE`](../../LICENSE); [`composer.json`](../../composer.json) `license` | None | None |
| DEC-004 | PHP Constraint Follows the Composer Package Standard Literally | ACTIVE | PHP platform contract | [DEC-004-php-constraint-follows-standard.md](DEC-004-php-constraint-follows-standard.md) | [`composer.json`](../../composer.json) `require.php`; [COMPOSER_PACKAGE_STANDARD.md](../php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md) §15.1 | None | None |
| DEC-005 | Repository on the Maatify-ltd Organization, PHP Namespace Stays Maatify | ACTIVE | Repository identity / namespace | [DEC-005-repository-org-and-namespace.md](DEC-005-repository-org-and-namespace.md) | [`composer.json`](../../composer.json) `name`, `homepage`, `autoload` | None | None |
| DEC-006 | Standards Manifest and Pinned Standards Live Inside the Package | ACTIVE | Standards adoption record | [DEC-006-standards-manifest-inside-package.md](DEC-006-standards-manifest-inside-package.md) | [`docs/php-engineering-standards/STANDARDS_MANIFEST.md`](../php-engineering-standards/STANDARDS_MANIFEST.md) | None | None |
| DEC-007 | The In-Memory Test Double Ships With the Package | ACTIVE | Public testing surface | [DEC-007-in-memory-test-double-ships.md](DEC-007-in-memory-test-double-ships.md) | `src/Testing/`; [`README.md`](../../README.md) | None | None |
| DEC-008 | Changelog Baseline Is the 1.0.0 Release-Candidate Series | ACTIVE | Release identity / changelog baseline | [DEC-008-changelog-baseline-rc.md](DEC-008-changelog-baseline-rc.md) | [`CHANGELOG.md`](../../CHANGELOG.md) | None | None |
| DEC-009 | The Package Is Host-Neutral and Ships No Project Seeds | ACTIVE | Package boundary / seed data | [DEC-009-host-neutral-no-project-seeds.md](DEC-009-host-neutral-no-project-seeds.md) | [`schema/settings.sql`](../../schema/settings.sql); [`README.md`](../../README.md) Seed Data | None | None |
| DEC-010 | Table Naming Follows the Package Prefix and Is Closed Inside the Identity Work Unit | ACTIVE | Schema identity | [DEC-010-table-naming-package-prefix.md](DEC-010-table-naming-package-prefix.md) | [`schema/settings.sql`](../../schema/settings.sql) | None | None |

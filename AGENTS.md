# Repository Instructions

Before planning, execution, or review, read the [AI Collaboration Workflow](docs/php-engineering-standards/standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) in full.

For the applicable standards and completed adoption state, use [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md). Adoption, upgrade, or manifest validation must follow the locally pinned [Standards Adoption Standard](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md).

Durable engineering decisions are discovered through the [Decision Index](docs/decisions/DECISIONS_INDEX.md); read the active decisions that apply before changing a concern they cover.

This package is developed as an independent library even while it lives inside the Athar platform repository: it must build and verify with no Host file (copy this directory elsewhere, run `composer install`, then `composer check:static`, `composer test`, `composer verify:consumer`; see the README "Development" section). It must not depend on Host code, Host configuration or Host data, and Host-specific seeds, wiring and migrations belong to the Host.

Project-specific rules or approved exceptions belong in this file. None are currently recorded.

List any path-scoped `AGENTS.md` files here with the paths they govern. No additional `AGENTS.md` files currently apply.

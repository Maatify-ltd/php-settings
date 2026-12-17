# Contributing to maatify/php-settings

`maatify/php-settings` owns typed application runtime settings (stored string values with a declared type, guarded updates, list and search) backed by MySQL/MariaDB through PDO. Authorization, auditing, caching, configuration of which keys exist, and the application's own seed data belong to the Host. See the [Package Reference](SETTINGS_PACKAGE_REFERENCE.md) and the [active decisions](https://github.com/Maatify-ltd/php-settings/blob/main/docs/decisions/DECISIONS_INDEX.md).

Contribute reproducible bug reports, documentation corrections, test coverage, or changes within the package's approved scope. Discuss changes to architecture, public contracts, schema guarantees, or package boundaries before implementation and follow the decision process in [AGENTS.md](https://github.com/Maatify-ltd/php-settings/blob/main/AGENTS.md).

## Local verification

Run full local verification from a complete Git checkout of this repository (distributed consumer archives exclude repository governance assets via `.gitattributes`). Run the vendor-independent PHP security guard and Composer capability check before resolving dependencies:

```bash
php scripts/verify-php-floor.php
scripts/verify-composer-capability.sh
composer update --no-interaction --prefer-dist --no-progress
composer validate --strict
composer check:static
composer test:unit
composer test:integration
composer verify:consumer
composer verify:examples
```

The Integration suite, the Consumer Verification Harness and the example smoke run use a disposable MariaDB through Docker Compose (`compose.integration.yaml`, started and removed by `scripts/with-integration-db.sh`). The README ["Development"](README.md#development) section lists every command, what it verifies and the CI mapping. Cover behavior changes through the relevant public entry point. Use the real database for changes to SQL, constraints, collation or transactions. Capture a failing test before correcting a reproducible defect and a passing result after it.

Do not commit `composer.lock`. This library validates both the latest compatible and the lowest supported dependency resolutions in CI.

## Pull requests

Explain the change, its scope, and the verification you ran. Include relevant tests and update any public contract, guide or example affected by the change. Follow the repository workflow and wait for applicable checks and review before requesting integration.

Send vulnerabilities through the private route in [SECURITY.md](SECURITY.md). Follow the [Code of Conduct](CODE_OF_CONDUCT.md) in project discussions.

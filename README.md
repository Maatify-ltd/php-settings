<div align="center">

# Settings

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status](https://img.shields.io/badge/Status-Release%20Candidate-blue)](CHANGELOG.md) [![Version](https://img.shields.io/badge/Version-1.0.0--rc.1-blue)](https://github.com/Maatify-ltd/php-settings/releases/tag/v1.0.0-rc.1) [![PHP](https://img.shields.io/badge/PHP-%5E8.4-8892BF)](composer.json) [![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE) [![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-brightgreen)](phpstan.neon)

[![Packagist](https://img.shields.io/badge/Registry-Packagist-F28D1A)](https://packagist.org/packages/maatify/php-settings) [![Monthly Downloads](https://img.shields.io/packagist/dm/maatify/php-settings?label=Monthly%20Downloads)](https://packagist.org/packages/maatify/php-settings) [![Total Downloads](https://img.shields.io/packagist/dt/maatify/php-settings?label=Total%20Downloads)](https://packagist.org/packages/maatify/php-settings) [![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)

[![Usage Guide](https://img.shields.io/badge/Docs-Usage%20Guide-informational)](docs/guides/USAGE_GUIDE.md) [![Examples](https://img.shields.io/badge/Docs-Examples-informational)](examples/) [![Package Reference](https://img.shields.io/badge/Docs-Package%20Reference-informational)](SETTINGS_PACKAGE_REFERENCE.md) [![Changelog](https://img.shields.io/badge/Docs-Changelog-informational)](CHANGELOG.md) [![Security Policy](https://img.shields.io/badge/Docs-Security%20Policy-informational)](SECURITY.md) [![Contributing Guide](https://img.shields.io/badge/Docs-Contributing%20Guide-informational)](CONTRIBUTING.md)

Framework-agnostic PHP library for typed application runtime settings on MySQL/MariaDB.

</div>

---

## Key Features

- Read settings by key as a string, boolean or integer through a small Consumer API, with explicit fallbacks for missing keys.
- Change values through a Management API that only accepts a change when the setting exists, is flagged editable and the value satisfies its declared type; add your own types through one interface.
- List, search, filter and paginate settings for an administration screen, and fetch the whole key/value map.
- Plain PDO persistence over one table, no container or framework required. The Host owns authorization, auditing, caching and which keys exist.

## Requirements

- PHP `^8.4` (`composer.json` technical compatibility constraint) with `ext-pdo` and `ext-pdo_mysql`. Verified in CI on PHP 8.4, 8.5, and 8.6 (latest stable patches meeting the pinned runtime security policy); future PHP 8 minors are forward-eligible in Composer but are not claimed as verified-supported until tested in CI.
- A MySQL-protocol database through PDO. The package is verified on MariaDB 11.8; other MySQL or MariaDB versions are not verified by this repository's gates.
- `maatify/exceptions` `^1.0`
- [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) `^1.1`

## Installation

`maatify/php-settings` `1.0.0-rc.1` is published as a **Release Candidate** (pre-release of the intended `1.0.0`) on [Packagist](https://packagist.org/packages/maatify/php-settings) (see the [GitHub Release](https://github.com/Maatify-ltd/php-settings/releases/tag/v1.0.0-rc.1)). No Stable release is published yet, and a Release Candidate does not establish a Stable support line.

Install this exact Release Candidate with:

```bash
composer require maatify/php-settings:1.0.0-rc.1
```

Install the schema once into your database. The package ships no seed rows: your application inserts the keys it needs.

```bash
mysql your_database < schema/settings.sql
```

## Quick Usage

Construct the services with your own eligible `PDO` connection (`PDO::ERRMODE_EXCEPTION`, `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`, and a strict SQL session):

```php
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\Settings\Consumer\Service\SettingValueService;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;

$queries = new PdoSettingQueryRepository($pdo);
$commands = new PdoSettingCommandRepository($pdo);

$values = new SettingValueService($queries);
$admin = new SettingManagementService($commands, $queries);

$maintenance = $values->getBool('maintenance');        // true only when the stored string casts to 1
$pageSize = $values->getOrDefaultInt('page_size', 20); // falls back only when the key is missing

$admin->updateValue(new UpdateSettingValueCommand('page_size', '50')); // locked, validated, and stored atomically
$settlement = $commands->lastSettlement();
if (! $settlement instanceof TransactionAttemptSettlementDTO || $settlement->hostAction !== TransactionAttemptHostActionEnum::None) {
    // Do not issue further SQL on $pdo; follow $settlement->hostAction (ResolveHostScope or StopAndReconcileConnection).
    throw new RuntimeException('Unconfirmed write settlement.');
}
```

Inspect `$commands->lastSettlement()` on **both** normal return and the throw path (for example in `catch`/`finally`) before issuing any further SQL on `$pdo`: catching a domain or driver exception alone is never clearance, and `null` or `MatchedMutationDispositionEnum::NoAccess` is never clearance to assume connection health. See [Connection prerequisites, ownership, and settlement](SETTINGS_PACKAGE_REFERENCE.md#connection-prerequisites-ownership-and-settlement) and the [Write failure table](SETTINGS_PACKAGE_REFERENCE.md#write-failure-table) for the canonical host-action rules.

See the [Usage Guide](docs/guides/USAGE_GUIDE.md) for the walkthroughs and the [examples](examples/) for runnable code.

## Public Runtime API

| Contract | Purpose |
|---|---|
| `Consumer\Service\SettingValueService` | Read a setting by key as string, bool or int, with `getOrDefault*` fallbacks |
| `Management\Service\SettingManagementService` | `getByKey`, `list`, `listAsKeyValue`, guarded `updateValue` |
| `Management\Command\UpdateSettingValueCommand` | Request to change one setting's value |
| `Management\Service\SettingValueTypeProviderInterface` and `DefaultSettingValueTypeProvider` | Which value types exist and whether a value suits a type |
| `Repository\SettingQueryRepositoryInterface`, `Repository\SettingCommandRepositoryInterface`, `Repository\GuardedSettingCommandRepositoryInterface` and the `Repository\Pdo\*` implementations | Storage contracts (including optional guarded atomic write capability) and the PDO implementations |
| `DTO\SettingDTO`, `DTO\SettingListItemDTO`, `DTO\SettingCollectionDTO` | Read models |
| `Enum\SettingValueTypeEnum` | The built-in value types |
| `Exception\SettingsNotFoundException`, `Exception\SettingsInvalidArgumentException`, `Exception\SettingsStorageException`, `Exception\SettingsStorageErrorCodeEnum`, `Exception\SettingsExceptionInterface` | The package's exceptions and storage error codes |
| `Testing\InMemorySettingValueService`, `Testing\InMemorySettingQueryRepository` | Test aids for consumers; not runtime components |

The complete inventory and the stable behavioral contract are in the [Package Reference](SETTINGS_PACKAGE_REFERENCE.md).

## Critical Runtime Behavior

- Values are stored and returned as strings. `getBool` is true when PHP's `(int)` cast of the stored string is 1 (`'1'`, `'01'`, `'1.5'` and `'1abc'` included); `getInt` is a plain `(int)` cast. The declared type is not consulted when reading.
- The default type provider validates writes: `bool` accepts `'0'` or `'1'`; `int` accepts an optional minus sign and digits; `date` and `datetime` accept any string PHP's `DateTimeImmutable` can parse, relative expressions such as `tomorrow` included.
- Key matching in the PDO repository follows the key column's collation, case-insensitive for the shipped schema.
- Official PDO writes are atomic and fail-closed: `SettingManagementService::updateValue()` uses `PdoSettingCommandRepository::updateValueGuarded()` (backed by `maatify/php-persistence` `PdoTransactionAttempt::runWithDecision()`) to lock the row, validate editability and type against that locked row, and update only `setting_value`; direct `PdoSettingCommandRepository::updateValue()` delegates to `PdoSafeMatchedMutationAttempt::runByIdentity()`. Idle autocommit connections run an owned transaction; active caller-owned connections join via an operation savepoint (pending until outer commit). Callers must supply an eligible strict-SQL PDO connection with `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` and inspect `$commands->lastSettlement()` before further SQL. Custom `SettingCommandRepositoryInterface` implementations remain supported without implementing the optional guarded interface.
- Reads are never cached by the package: each read calls the configured repository, with no cache inside the service. With the PDO repository that is a database query; the in-memory test double reads its array.

## Exception and Error Propagation

The package raises `SettingsNotFoundException` (HTTP 404 semantics), `SettingsInvalidArgumentException` (400 semantics, including pagination `$page < 1` or `$perPage < 1`), and `SettingsStorageException` (500 system semantics with settings-owned `SettingsStorageErrorCodeEnum` codes for non-`PDO::ERRMODE_EXCEPTION` connections, non-strict SQL mode, schema-resolution or reentrant-write failures, non-throwing statement/cursor or write-guard failures, and malformed stored rows), all implementing `SettingsExceptionInterface`. Custom `SettingValueTypeProviderInterface` throwables propagate unchanged without wrapping (implementing `SettingsExceptionInterface` only when the thrown object itself does, such as `SettingsInvalidArgumentException`, and not otherwise). Database driver failures surface as `PDOException` unchanged, and failures owned by `maatify/php-persistence` (`PaginationExecutionException`, `InvalidTransactionConfigurationException`, `MatchedMutationExecutionException`, `TransactionExecutionException`) propagate unchanged; storage failures never fall back to `getOrDefault*` defaults.

## Security and Trust Boundaries

The package performs no authorization, no auditing and no rate limiting: whoever can reach `SettingManagementService` can change every editable setting. Gate those calls in your application. Do not store secrets in settings. Values are bound as PDO parameters; the search text of `list()` is a `LIKE` pattern whose wildcards are not escaped.

## Examples

Five runnable examples in [`examples/`](examples/) use the production autoload and the public API only: [read values](examples/01-read-values.php), [update values](examples/02-update-values.php), [list and search](examples/03-list-and-search.php), [a custom type](examples/04-custom-type.php) and [testing with the in-memory double](examples/05-test-with-in-memory-double.php).

## Documentation

- [Usage Guide](docs/guides/USAGE_GUIDE.md): integration workflows, capability map and boundaries.
- [Package Reference](SETTINGS_PACKAGE_REFERENCE.md): the stable public and behavioral contract.
- [Schema](schema/settings.sql): the table the package persists to.
- [Changelog](CHANGELOG.md), [Security Policy](SECURITY.md) and [Contributing Guide](CONTRIBUTING.md).

## Quality Status

PHPStan level `max` (no baseline, no ignored errors) over `src`, `tests`, `scripts` and `examples`; PHP-CS-Fixer (`@PER-CS3x0`, non-risky) dry-run formatting check; unit tests; integration tests on a real MariaDB with a residue check; a Consumer Verification Harness that installs the package into a clean project; and a smoke run of every example. These gates run in the standalone [CI workflow](.github/workflows/ci.yml) on PHP 8.4 (latest and lowest dependencies), PHP 8.5 (latest) and PHP 8.6 (latest). Current published pre-release: `1.0.0-rc.1` (Release Candidate on [Packagist](https://packagist.org/packages/maatify/php-settings); no Stable release is published yet).

## Development

Full development and CI verification runs from a complete Git checkout of this repository (distributed package archives exclude repository governance assets via `.gitattributes`, so governance-dependent checks such as `scripts/verify-php-floor.php` and `StandardsAdoptionTest` apply to the Git checkout rather than consumer installations).

In a qualifying local run, execute the vendor-independent PHP runtime security guard (`php scripts/verify-php-floor.php`) and Composer capability check (`scripts/verify-composer-capability.sh`) **before** resolving dependencies (`composer update` / `composer install`), then run the Composer verification scripts below from the package root. The Integration suite, the Consumer Verification Harness and the example smoke run need Docker with the Compose plugin; the Unit suite and the static checks do not.

| Command | What it verifies |
|---|---|
| `composer validate --strict` | Composer contract |
| `composer check:static` | Strict validate, PHP constraint boundary, syntax, whitespace, PHPStan max, code style |
| `composer verify:php-constraint` | `require.php` (`^8.4`) accepts PHP 8.4.0 through PHP 8.99.0 and rejects 8.3.99 and 9.0.0 (simulated via Composer Semver; no insecure interpreter is run) |
| `composer verify:php-floor` | Vendor-independent guard proving the actual installed PHP interpreter satisfies the pinned `std-php-runtime-security` 1.0.0 floors (8.4.28, 8.5.13) or reviewed PHP 8.6.1 branch evidence |
| `composer verify:release-artifact` | Mechanical Release Artifact Verification (RAV) on an isolated, Git-blob-verified checkout of an exact candidate SHA (`-- --target=1.0.0-rc.1 --sha=<40-hex-sha> [--evidence-out=<path>]`): checks mechanical obligations and both `git archive` and `composer archive`, surfacing semantic obligations for Lead review |
| `composer verify:published-artifact` | Post-publication Published Artifact Verification (PAV) in an isolated external Composer root (`-- --target=1.0.0-rc.1 --qualified-sha=<40-hex-sha> --rav-evidence=<path> --lead-acceptance-ref=<ref> --lead-acceptance-rav-sha256=<64-hex> [--evidence-out=<path>]`): run only after external publication to prove `installation-source: dist` and exact file correspondence |
| `composer verify:composer-capability` | Composer 2.10 or newer, needed for the dependency-policy gate |
| `composer lint:workflows` | Pinned, checksum-verified actionlint over every workflow file |
| `composer analyse` | PHPStan level `max` over `src`, `tests`, `scripts` and `examples`, no baseline |
| `composer format:check` | Non-mutating PHP-CS-Fixer dry-run check (`@PER-CS3x0`, non-risky); `composer format` applies the same configuration |
| `composer test:unit` | Unit suite, no infrastructure |
| `composer test:integration` | Integration suite on a real MariaDB (runs twice, then a residue check) |
| `composer test` | Unit + Integration |
| `composer verify:consumer` | Consumer Verification Harness: installs the package into a clean project and runs a workflow on the real database, twice |
| `composer verify:examples` | Runs every root example on a freshly installed schema |

`composer test:integration`, `composer verify:consumer` and `composer verify:examples` share one orchestration (`scripts/with-integration-db.sh`) over one Compose definition (`compose.integration.yaml`): start the database, wait for its health check, run the command with `SETTINGS_INTEGRATION_DB_DSN` / `_USER` / `_PASSWORD` (temporary, per-run, non-production), then tear everything down including volumes, on success and failure; a failed teardown fails the run. The tests refuse to touch any database that is not provably this run's disposable instance (loopback host, `settings_integration`, user `settings_it`, and a per-run marker database), so running PHPUnit directly with foreign settings fails before any `DROP`. Set `SETTINGS_INTEGRATION_MARIADB_IMAGE` to run against another MariaDB version (default `mariadb:11.8`).

### CI

`.github/workflows/ci.yml` (standalone, pinned actions, pinned checksum-verified Composer 2.11.4, least privilege) runs the same entry points across 7 jobs: `Quality` (PHP 8.4 latest on effective actual PHP platform: security floor guard, strict validate, resolve, actual platform check, `composer audit --no-interaction --abandoned=fail`, `composer check:static` including formatting), `Workflow lint`, four `Tests` lanes on PHP 8.4 (latest and lowest dependencies), PHP 8.5 (latest) and PHP 8.6 (latest) (each running the PHP security guard first, then strict validate, resolution, actual platform check, audit, PHPStan max, Unit, Integration, Consumer Verification Harness and example smoke run), and the stable `Package CI gate` that branch protection should require.

Release-artifact mechanical verification is also available via the manual [Release Artifact Verification workflow](.github/workflows/release-artifact-verification.yml) (`workflow_dispatch`) for an exact candidate SHA and target, checking out that exact SHA, verifying its Git blobs, running the same `scripts/verify-release-artifact.php` command as local verification, and uploading the complete JSON evidence as a workflow artifact (`rav-evidence-<target>-<sha>`). Mechanical RAV does not perform Lead semantic review or grant release qualification; PAV (`scripts/verify-published-artifact.php`) runs only after external publication, evaluates distribution integrity rather than Publication State, rejects `source` fallback, and does not replace the Consumer Verification Harness. Historical RAV and PAV evidence stays bound to its exact qualified SHA; running RAV for a future release applies to a newly prepared candidate target rather than live post-publication documentation on `main`.

## License

This package is proprietary. Obtain written authorization before use by
requesting a free license from [support@maatify.dev](mailto:support@maatify.dev).
Include your organization name, if applicable, and an email address for the person who should
receive security advisories and critical update notices. Maatify Ltd. uses those
details to administer licenses and send those notices. See [LICENSE](LICENSE)
for the terms.

## Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>

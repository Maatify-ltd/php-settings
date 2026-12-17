<div align="center">

# Settings

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status](https://img.shields.io/badge/Status-Development-blue)](README.md) [![PHP](https://img.shields.io/badge/PHP-%3E%3D8.4.27%20%3C8.5.0%20%7C%7C%20%3E%3D8.5.12%20%3C8.6.0-8892BF)](composer.json) [![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE) [![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-brightgreen)](phpstan.neon)

[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)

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

- PHP `>=8.4.27 <8.5.0 || >=8.5.12 <8.6.0` with `ext-pdo` and `ext-pdo_mysql`
- A MySQL-protocol database through PDO. The package is verified on MariaDB 11.8; other MySQL or MariaDB versions are not verified by this repository's gates.
- `maatify/exceptions` `^1.0`

## Installation

`maatify/php-settings` is not published to a Composer registry yet; the first release is prepared as the release candidate `1.0.0-rc.1`. Until it is published there is no registry install command to run, and the package is consumed from source by the application that carries it.

Install the schema once into your database. The package ships no seed rows: your application inserts the keys it needs.

```bash
mysql your_database < schema/settings.sql
```

## Quick Usage

Construct the services with your own `PDO` connection (use `PDO::ERRMODE_EXCEPTION`):

```php
use Maatify\Settings\Consumer\Service\SettingValueService;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;

$queries = new PdoSettingQueryRepository($pdo);

$values = new SettingValueService($queries);
$admin = new SettingManagementService(new PdoSettingCommandRepository($pdo), $queries);

$maintenance = $values->getBool('maintenance');        // true only when the stored string casts to 1
$pageSize = $values->getOrDefaultInt('page_size', 20); // falls back only when the key is missing

$admin->updateValue(new UpdateSettingValueCommand('page_size', '50')); // validated, then stored
```

See the [Usage Guide](docs/guides/USAGE_GUIDE.md) for the walkthroughs and the [examples](examples/) for runnable code.

## Public Runtime API

| Contract | Purpose |
|---|---|
| `Consumer\Service\SettingValueService` | Read a setting by key as string, bool or int, with `getOrDefault*` fallbacks |
| `Management\Service\SettingManagementService` | `getByKey`, `list`, `listAsKeyValue`, guarded `updateValue` |
| `Management\Command\UpdateSettingValueCommand` | Request to change one setting's value |
| `Management\Service\SettingValueTypeProviderInterface` and `DefaultSettingValueTypeProvider` | Which value types exist and whether a value suits a type |
| `Repository\SettingQueryRepositoryInterface`, `Repository\SettingCommandRepositoryInterface` and the `Repository\Pdo\*` implementations | Storage contracts and the PDO implementation |
| `DTO\SettingDTO`, `DTO\SettingListItemDTO`, `DTO\SettingCollectionDTO` | Read models |
| `Enum\SettingValueTypeEnum` | The built-in value types |
| `Exception\SettingsNotFoundException`, `Exception\SettingsInvalidArgumentException`, `Exception\SettingsExceptionInterface` | The package's domain failures |
| `Testing\InMemorySettingValueService`, `Testing\InMemorySettingQueryRepository` | Test aids for consumers; not runtime components |

The complete inventory and the stable behavioral contract are in the [Package Reference](SETTINGS_PACKAGE_REFERENCE.md).

## Critical Runtime Behavior

- Values are stored and returned as strings. `getBool` is true when PHP's `(int)` cast of the stored string is 1 (`'1'`, `'01'`, `'1.5'` and `'1abc'` included); `getInt` is a plain `(int)` cast. The declared type is not consulted when reading.
- The default type provider validates writes: `bool` accepts `'0'` or `'1'`; `int` accepts an optional minus sign and digits; `date` and `datetime` accept any string PHP's `DateTimeImmutable` can parse, relative expressions such as `tomorrow` included.
- Key matching in the PDO repository follows the key column's collation, case-insensitive for the shipped schema.
- Reads are never cached by the package: each read calls the configured repository, with no cache inside the service. With the PDO repository that is a database query; the in-memory test double reads its array.

## Exception and Error Propagation

The package raises `SettingsNotFoundException` (HTTP 404 semantics) and `SettingsInvalidArgumentException` (400 semantics), both implementing `SettingsExceptionInterface`. Database failures surface as `PDOException` when the connection uses exception mode; they are not wrapped. A `RuntimeException` is raised by the PDO query repository when a statement fails on a connection that does not throw.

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

PHPStan level `max` (no baseline, no ignored errors) over `src`, `tests`, `scripts` and `examples`; PHP-FIG PER Coding Style 3.1 verification; unit tests; integration tests on a real MariaDB with a residue check; a Consumer Verification Harness that installs the package into a clean project; and a smoke run of every example. These gates run in the standalone [CI workflow](.github/workflows/ci.yml) (PHP 8.4 and 8.5, latest and lowest dependencies). The package is in development and unpublished.

## Development

These commands run from the package root after `composer install`. The Integration suite, the Consumer Verification Harness and the example smoke run need Docker with the Compose plugin; the Unit suite and the static checks do not.

| Command | What it verifies |
|---|---|
| `composer validate --strict` | Composer contract |
| `composer check:static` | Strict validate, PHP constraint boundary, syntax, whitespace, PHPStan max, code style |
| `composer verify:php-constraint` | `require.php` accepts each supported minor's patch floor, rejects the patch below it and the next minor (simulated; no old interpreter is run) |
| `composer verify:php-floor` | The installed PHP patch is at or above its minor's floor (recorded in the output) |
| `composer verify:composer-capability` | Composer 2.10 or newer, needed for the dependency-policy gate |
| `composer lint:workflows` | Pinned, checksum-verified actionlint over every workflow file |
| `composer analyse` | PHPStan level `max` over `src`, `tests`, `scripts` and `examples`, no baseline |
| `composer format:check` | PER Coding Style 3.1 delta verifier plus php-cs-fixer dry run; `composer format` applies the fixer part |
| `composer test:unit` | Unit suite, no infrastructure |
| `composer test:integration` | Integration suite on a real MariaDB (runs twice, then a residue check) |
| `composer test` | Unit + Integration |
| `composer verify:consumer` | Consumer Verification Harness: installs the package into a clean project and runs a workflow on the real database, twice |
| `composer verify:examples` | Runs every root example on a freshly installed schema |

`composer test:integration`, `composer verify:consumer` and `composer verify:examples` share one orchestration (`scripts/with-integration-db.sh`) over one Compose definition (`compose.integration.yaml`): start the database, wait for its health check, run the command with `SETTINGS_INTEGRATION_DB_DSN` / `_USER` / `_PASSWORD` (temporary, per-run, non-production), then tear everything down including volumes, on success and failure; a failed teardown fails the run. The tests refuse to touch any database that is not provably this run's disposable instance (loopback host, `settings_integration`, user `settings_it`, and a per-run marker database), so running PHPUnit directly with foreign settings fails before any `DROP`. Set `SETTINGS_INTEGRATION_MARIADB_IMAGE` to run against another MariaDB version (default `mariadb:11.8`).

### CI

`.github/workflows/ci.yml` (standalone, pinned actions, least privilege) runs the same entry points: `Quality` (validate, resolve, platform check, `composer audit --abandoned=fail` on Composer 2.10+, `composer check:static`), `Workflow lint`, `Tests` on PHP 8.4 (latest and lowest dependencies) and PHP 8.5 (unit, Integration, Consumer Harness and example smoke run, each job verifying the installed PHP patch floor first), and the stable `Package CI gate` that branch protection should require. While the package lives inside the Athar repository, the Host runs the same package entry points as part of its own `composer check:all` (`docker/ci/check-settings-package.sh`).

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

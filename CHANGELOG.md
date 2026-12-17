# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [1.0.0-rc.1]

First release candidate of the intended `1.0.0`. It is being prepared and is not published.

### Added

- Consumer API: `SettingValueService` reads a setting by key as a string, boolean or integer, with `getOrDefault*` variants that fall back only when the key is missing.
- Management API: `SettingManagementService` reads one setting, lists settings with a global search, column filters and pagination, returns a key/value map, and updates a value only when the setting exists, is editable and the value satisfies its declared type.
- Value types: `SettingValueTypeEnum` (`bool`, `int`, `string`, `date`, `datetime`), `DefaultSettingValueTypeProvider`, and the `SettingValueTypeProviderInterface` extension point for application-specific types.
- DTOs and command: `SettingDTO`, `SettingListItemDTO`, `SettingCollectionDTO` and `UpdateSettingValueCommand`.
- Persistence: `PdoSettingQueryRepository` and `PdoSettingCommandRepository` over the `maa_settings_settings` table, with the MySQL/MariaDB schema in `schema/settings.sql` (no seed rows; the consuming application owns its keys). `PdoSettingQueryRepository::list()` delegates pagination execution to [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) (`^1.1`), enforces `PDO::ERRMODE_EXCEPTION` before every read without mutating caller connection attributes, and hydrates stored rows fail-closed.
- Exceptions: `SettingsNotFoundException`, `SettingsInvalidArgumentException` (including `invalidPaginationPage` and `invalidPaginationPerPage`), and `SettingsStorageException` (with settings-owned `SettingsStorageErrorCodeEnum` codes) built on `maatify/exceptions`, marked by `SettingsExceptionInterface`.
- Invalid-input & failure diagnostics: `list()` now rejects `$page < 1` or `$perPage < 1` before SQL with `SettingsInvalidArgumentException` in both `PdoSettingQueryRepository` and `InMemorySettingQueryRepository` (previously `$page < 1` produced a database negative-offset `PDOException` in PDO and clamped the slice offset to 0 in the in-memory double, while `$perPage < 1` was not rejected upfront as an invalid pagination precondition); non-`PDO::ERRMODE_EXCEPTION` connections and non-throwing or unconfirmed-SQLSTATE direct read failures (`findByKey`, `listAsKeyValue`) raise `SettingsStorageException` instead of raw `\RuntimeException` or silent fallback, while `PdoPaginator`-managed failures inside `list()` propagate as shared `maatify/php-persistence` exceptions unchanged.
- Test support for consumers: `InMemorySettingValueService` and `InMemorySettingQueryRepository` in `Maatify\Settings\Testing`.
- Documentation: README, Package Reference (including Operational Read classification, transaction/snapshot boundaries, and read failure table), Usage Guide, five runnable examples, `llms.txt`, security policy, contributing guide and code of conduct.
- Verification: Unit and real-database Integration suites, a Consumer Verification Harness, example smoke execution, PHPStan level max, non-risky PHP-CS-Fixer (`@PER-CS3x0`) formatting verification, a vendor-independent PHP runtime security guard, and a standalone CI workflow (PHP 8.4 latest/lowest, 8.5 latest, 8.6 latest).

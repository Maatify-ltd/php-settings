# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [1.0.0-rc.1] - 2026-12-18

First release candidate of the intended `1.0.0`.

### Added

- Consumer API: `SettingValueService` reads a setting by key as a string, boolean or integer, with `getOrDefault*` variants that fall back only when the key is missing.
- Management API: `SettingManagementService` reads one setting, lists settings with a global search, column filters and pagination, returns a key/value map, and updates a value only when the setting exists, is editable and the value satisfies its declared type.
- Value types: `SettingValueTypeEnum` (`bool`, `int`, `string`, `date`, `datetime`), `DefaultSettingValueTypeProvider`, and the `SettingValueTypeProviderInterface` extension point for application-specific types.
- DTOs and command: `SettingDTO`, `SettingListItemDTO`, `SettingCollectionDTO` and `UpdateSettingValueCommand`.
- Persistence: `PdoSettingQueryRepository` and `PdoSettingCommandRepository` over the `maa_settings_settings` table, with the MySQL/MariaDB schema in `schema/settings.sql` (no seed rows; the consuming application owns its keys). `PdoSettingQueryRepository::list()` delegates pagination execution to [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) (`^1.1`), enforces `PDO::ERRMODE_EXCEPTION` before every read without mutating caller connection attributes, and hydrates stored rows fail-closed. `PdoSettingCommandRepository` implements the optional additive `GuardedSettingCommandRepositoryInterface`: direct `updateValue()` delegates to `PdoSafeMatchedMutationAttempt::runByIdentity()` (`SafeMatchedIdentityMutationPlan`, `MatchedMutationIdentityDomain::text()`), `updateValueGuarded()` runs an atomic locking read, pure validation callback, and guarded `UPDATE` inside `PdoTransactionAttempt::runWithDecision()` (used automatically by `SettingManagementService::updateValue()` while preserving legacy delegation for custom `SettingCommandRepositoryInterface` implementations), and `lastSettlement()` exposes the actual shared settlement receipt without I/O.
- Exceptions: `SettingsNotFoundException`, `SettingsInvalidArgumentException` (including `invalidPaginationPage` and `invalidPaginationPerPage`), and `SettingsStorageException` (with settings-owned `SettingsStorageErrorCodeEnum` codes for both read and write boundaries) built on `maatify/exceptions`, marked by `SettingsExceptionInterface`.
- Operational prerequisites & failure diagnostics: `list()` rejects `$page < 1` or `$perPage < 1` before SQL with `SettingsInvalidArgumentException` in both `PdoSettingQueryRepository` and `InMemorySettingQueryRepository`. `PdoSettingCommandRepository` requires an eligible non-persistent `pdo_mysql` connection with `PDO::ERRMODE_EXCEPTION`, `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` at construction, and strict SQL mode (`STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`), supporting owned transactions on idle autocommit sessions and savepoint participation inside caller-owned transactions with explicit settlement inspection (`lastSettlement()`). Non-`PDO::ERRMODE_EXCEPTION` connections, non-strict SQL mode on guarded writes, schema-resolution or reentrant-write failures, non-throwing/unconfirmed-SQLSTATE read/write failures, and malformed rows raise `SettingsStorageException`, while `\PDOException`, shared `maatify/php-persistence` exceptions, and custom type-provider throwables propagate unchanged.
- Test support for consumers: `InMemorySettingValueService` and `InMemorySettingQueryRepository` in `Maatify\Settings\Testing`.
- Documentation: README, Package Reference (including Operational Read classification, transaction/snapshot boundaries, and read failure table), Usage Guide, five runnable examples, `llms.txt`, security policy, contributing guide and code of conduct.
- Verification: Unit and real-database Integration suites, a Consumer Verification Harness, example smoke execution, PHPStan level max, non-risky PHP-CS-Fixer (`@PER-CS3x0`) formatting verification, a vendor-independent PHP runtime security guard, repository-owned Release Artifact Verification (RAV) and Published Artifact Verification (PAV) scripts, and a standalone CI workflow (PHP 8.4 latest/lowest, 8.5 latest, 8.6 latest).

[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-settings/releases/tag/v1.0.0-rc.1

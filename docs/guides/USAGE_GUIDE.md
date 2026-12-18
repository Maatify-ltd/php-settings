# Usage Guide

How to use `maatify/php-settings` from an application. The stable contract is the [Package Reference](../../SETTINGS_PACKAGE_REFERENCE.md); this guide shows the workflows. This artifact targets the release candidate `1.0.0-rc.1` (Publication State at qualification: `1.0.0-rc.1` is `unpublished`; only the `dev-main` development branch reference is exposed on Packagist at qualification, with no published SemVer release or Stable support line).

## When to use this package

Use it when your application needs a small set of runtime values that operators can change without a deployment (for example a maintenance flag, a page size or a retention period), kept in one database table with a declared type per value, read by key from code and edited through a guarded administrative operation.

## Requirements

- PHP `^8.4` (`composer.json` technical compatibility constraint; verified in CI on PHP 8.4, 8.5, and 8.6) with `ext-pdo` and `ext-pdo_mysql`
- A MySQL-protocol database through PDO (verified on MariaDB 11.8) with an eligible non-persistent connection using `PDO::ERRMODE_EXCEPTION`, `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` at construction, and strict SQL mode (`STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`) for PDO writes
- `maatify/exceptions` `^1.0`
- [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) `^1.1`
- The schema installed once: `mysql your_database < schema/settings.sql`

## Non-goals

- No caching: each read calls the configured repository, with no cache inside the service (with the PDO repository that is a database query). Cache in your application if you need it.
- No authorization, auditing or rate limiting around the management operations.
- No creation or deletion of settings through the API: your application inserts its own rows, and `UpdateSettingValueCommand` only changes the value of an existing one.
- No seed data, no container or framework bindings, no secrets storage.

## Capability map

| Capability | Walkthrough | Example |
|---|---|---|
| Install the schema and own your keys | [Install the schema and own your keys](#install-the-schema-and-own-your-keys) | [01-read-values.php](../../examples/01-read-values.php) |
| Read a value as string, bool or int | [Read a setting](#read-a-setting) | [01-read-values.php](../../examples/01-read-values.php) |
| Change a value with validation | [Change a setting](#change-a-setting) | [02-update-values.php](../../examples/02-update-values.php) |
| List, search, filter and paginate | [List and search settings](#list-and-search-settings) | [03-list-and-search.php](../../examples/03-list-and-search.php) |
| Add an application-specific value type | [Add a custom value type](#add-a-custom-value-type) | [04-custom-type.php](../../examples/04-custom-type.php) |
| Test application code without a database | [Test without a database](#test-without-a-database) | [05-test-with-in-memory-double.php](../../examples/05-test-with-in-memory-double.php) |

Every walkthrough below follows the path `Input → Public Call → Result → Boundary`.

## Install the schema and own your keys

- **Input:** an empty database and `schema/settings.sql`.
- **Public call:** run the SQL file once, then insert one row per setting your application needs: `setting_key` (unique, up to 64 characters), `setting_value` (a string up to 255 characters), `value_type` (for example `bool`), `is_admin_editable` (0 or 1) and an optional `admin_note`.
- **Result:** the table `maa_settings_settings` with your rows.
- **Boundary:** the package ships no rows and never creates or deletes a setting. Key lookup follows the key column's collation (case-insensitive, utf8mb4 unicode collation).

## Read a setting

- **Input:** a key. Build `SettingValueService` once over a `PdoSettingQueryRepository`.
- **Public call:** `getValue`, `getString`, `getBool`, `getInt`, or `getOrDefault`, `getOrDefaultBool`, `getOrDefaultInt` when a missing key is an acceptable state.
- **Result:** the stored value as a string, or a bool/int conversion of it.
- **Boundary:** conversions are plain casts of the stored string and ignore the declared type: `getBool` is true when `(int)` of the string is 1 (`'1'`, `'01'`, `'1.5'`, `'1abc'`), false for `'0'`, `'true'`, `'2'` and the empty string; `getInt` returns 0 for non-numeric text. A missing key raises `SettingsNotFoundException`; only the `getOrDefault*` methods turn that into a fallback. Storage, PDO mode, and row-hydration failures raise `PDOException` or `SettingsStorageException` and never fall back to defaults.

See [example 01](../../examples/01-read-values.php).

## Change a setting

- **Input:** an `UpdateSettingValueCommand` with a non-blank key and the new value as a string.
- **Public call:** `SettingManagementService::updateValue($command)`.
- **Result:** `void`; the write settled. A `void` return does not by itself mean durable when running inside a caller-owned outer transaction (the change remains pending until the caller commits) nor that a row changed when the new value equals the stored value (no-op).
- **Boundary:** the checks run in order and nothing is written when one fails: the key must exist (`SettingsNotFoundException`), the setting must be editable (`SettingsInvalidArgumentException`), and the value must satisfy the declared type (`SettingsInvalidArgumentException`). The declared type itself is never changed. With the official `PdoSettingCommandRepository`, locking read, validation, and guarded `UPDATE` execute atomically inside one owned transaction (on an idle autocommit connection) or an operation savepoint (inside an active caller-owned transaction, pending until outer commit); identical values succeed as a no-op without changing `updated_at`. Keep a reference to `$commandRepo` and gate every subsequent SQL call (including reads, outer commit/rollback, or cleanup) on `$commandRepo->lastSettlement()` after every return or caught exception — catching a domain exception alone is not clearance if cleanup was unconfirmed. Custom `SettingCommandRepositoryInterface` implementations without `GuardedSettingCommandRepositoryInterface` keep the legacy read-then-write delegation and own their own concurrency isolation. Authorization and auditing are the caller's responsibility.

See [example 02](../../examples/02-update-values.php).

## List and search settings

- **Input:** a one-based page, a page size, an optional search text and optional column filters.
- **Public call:** `SettingManagementService::list($page, $perPage, $search, $filters)`; `listAsKeyValue()` for the whole map; `getByKey($key)` for one setting's detail.
- **Result:** `['data' => list<SettingListItemDTO>, 'pagination' => ['page', 'per_page', 'total', 'filtered']]`, ordered by identity ascending. Wrap `data` in `SettingCollectionDTO` for a JSON response. `listAsKeyValue()` returns `array<int|string, string>`: under PHP array semantics, canonical integer string keys (such as `'1'`) become `int` array keys while non-canonical numeric strings (such as `'01'`) remain `string` keys.
- **Boundary (shared):** `list` requires `$page >= 1` and `$perPage >= 1` (values below 1 raise `SettingsInvalidArgumentException`), returns the requested page plus the counts, and a positive page past the end returns an empty list with the counts. The remaining rules depend on the repository behind the service.
- **PDO repository** (`PdoSettingQueryRepository`, the production path): delegates pagination execution to [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) (`PdoPaginator::paginate`), requires `PDO::ERRMODE_EXCEPTION`, and provides no shared snapshot guarantee across its separate count and data reads — a transaction alone is not enough, so callers needing a consistent snapshot own both the transaction and a qualifying isolation level on their connection (for example InnoDB `REPEATABLE READ` with consistent nonlocking reads). `listAsKeyValue()` executes without `ORDER BY` (entry order is unspecified) and hydrates only `setting_key` and `setting_value` fail-closed. The search matches the key or the administrator note as a substring; the filters `id`, `key`, `admin_note`, `is_admin_editable` and `value_type` combine with AND and other filter keys are ignored. `LIKE` wildcards typed by a user are not escaped. A whitespace-only search applies no search, and any positive `$perPage` is honored.
- **In-memory double** (`InMemorySettingQueryRepository`, tests only): enforces `$page >= 1` and `$perPage >= 1` (`SettingsInvalidArgumentException`), searches the key only without trimming (whitespace is compared as text), and rejects any column filter with a `LogicException`.

See [example 03](../../examples/03-list-and-search.php).

## Add a custom value type

- **Input:** a type identifier of your own (up to 16 characters, stored in `value_type`) and a rule for its values.
- **Public call:** implement `SettingValueTypeProviderInterface` (`all`, `isValid`, `label`, `validate`), delegate the built-in types to `DefaultSettingValueTypeProvider`, and pass your provider as the third argument of `SettingManagementService`.
- **Result:** updates to settings of your type are validated by your rule, built-in types keep their rules.
- **Boundary:** the provider is consulted on writes only; reads never validate. Because `SettingValueTypeProviderInterface::validate()` executes inside an active locking transaction scope during guarded writes, it must be pure (no I/O or SQL on the connection, no reentrant repository calls, no transaction control, and no external side effects; see the interface contract). Any throwable raised by a custom provider propagates unchanged without wrapping, and `SettingsExceptionInterface` membership follows the throwable's actual class rather than its origin: throw `SettingsInvalidArgumentException::invalidValueForType()` to refuse a value under `SettingsExceptionInterface` (HTTP 400 semantics) like the built-in refusals (any other `SettingsExceptionInterface` exception also stays under that marker), whereas an independent throwable such as `\RuntimeException` does not implement `SettingsExceptionInterface`.

See [example 04](../../examples/04-custom-type.php).

## Test without a database

- **Input:** the settings your code under test reads, as a `key => string` array.
- **Public call:** `InMemorySettingValueService::make([...])` returns the real `SettingValueService`; `InMemorySettingQueryRepository` backs it and can be used on its own.
- **Result:** the production read path over in-memory rows.
- **Boundary:** a test aid, not a runtime component. Keys are compared exactly (case-sensitive), the search covers the key only, column filters are rejected with a `LogicException`, and every setting is reported as an editable `int` with identity 1 by `findByKey`.

See [example 05](../../examples/05-test-with-in-memory-double.php).

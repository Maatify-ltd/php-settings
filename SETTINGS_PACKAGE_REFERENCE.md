# Settings Package Reference

The canonical reference for the stable public, runtime and behavioral contract of `maatify/php-settings`, including the complete Public Runtime API inventory. For workflows see the [Usage Guide](docs/guides/USAGE_GUIDE.md); for an overview see the [README](README.md).

## Publication status

The package is in development and is not published. The version this reference describes is the release candidate `1.0.0-rc.1`, which is being prepared; no version is externally resolvable yet and nothing here claims otherwise. After a release is published this section reports the verified status of the exact version it names.

## Source topology

Single Capability with a Management and a Consumer use case. Namespace root `Maatify\Settings\`, mapped to `src/`:

```text
Consumer/Service/       SettingValueService
DTO/                    SettingDTO, SettingListItemDTO, SettingCollectionDTO
Enum/                   SettingValueTypeEnum
Exception/              SettingsExceptionInterface, SettingsNotFoundException, SettingsInvalidArgumentException, SettingsStorageException, SettingsStorageErrorCodeEnum
Management/Command/     UpdateSettingValueCommand
Management/Service/     SettingManagementService, SettingValueTypeProviderInterface, DefaultSettingValueTypeProvider
Repository/             SettingQueryRepositoryInterface, SettingCommandRepositoryInterface
Repository/Pdo/         PdoSettingQueryRepository, PdoSettingCommandRepository
Testing/                InMemorySettingValueService, InMemorySettingQueryRepository
```

The package ships no container or framework bindings; the consumer constructs the services (see the README Quick Usage).

## Schema

`schema/settings.sql` creates one table, `maa_settings_settings` (InnoDB, utf8mb4, collation `utf8mb4_unicode_ci`, no seed rows):

| Column | Type | Meaning |
|---|---|---|
| `id` | `INT UNSIGNED`, auto increment, primary key | Internal row identity |
| `setting_key` | `VARCHAR(64) NOT NULL`, unique (`uq_maa_settings_settings_setting_key`) | Stable business identifier; uniqueness and lookups follow the collation, so they are case-insensitive |
| `setting_value` | `VARCHAR(255) NOT NULL DEFAULT ''` | Current value as a string; a longer value is rejected by the database |
| `value_type` | `VARCHAR(16) NOT NULL` | Declared type identifier |
| `is_admin_editable` | `TINYINT(1) NOT NULL DEFAULT 0`, indexed (`idx_maa_settings_settings_is_admin_editable`) | Whether the management service may change the value |
| `admin_note` | `TEXT NULL` | Internal documentation of the setting |
| `created_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP` | Creation time |
| `updated_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` | Refreshed by the database only when a row actually changes |

The table has no foreign keys and no joins to Host tables.

## Public Runtime API

### `Consumer\Service\SettingValueService` (final)

`__construct(SettingQueryRepositoryInterface $queryRepo)`. Read-only; every call queries the repository (no caching).

| Method | Returns | Behavior |
|---|---|---|
| `getValue(string $settingKey)` | `string` | The stored string. Throws `SettingsNotFoundException` when no setting has that key. How keys are matched is decided by the repository (PDO: column collation, case-insensitive; in-memory double: exact). |
| `getString(string $settingKey)` | `string` | Same as `getValue`. |
| `getBool(string $settingKey)` | `bool` | True when PHP's `(int)` cast of the stored string is 1: `'1'`, `'01'`, `'1.5'` and `'1abc'` are true; `'0'`, `'2'`, `'true'` and `''` are false. The declared type is not consulted. |
| `getInt(string $settingKey)` | `int` | PHP's `(int)` cast of the stored string; non-numeric text gives 0. |
| `getOrDefault(string $settingKey, string $default)` | `string` | The stored string, or `$default` when the key is missing. |
| `getOrDefaultBool(string $settingKey, bool $default)` | `bool` | `getBool`, or `$default` when the key is missing. |
| `getOrDefaultInt(string $settingKey, int $default)` | `int` | `getInt`, or `$default` when the key is missing. |

Only a missing key falls back in the `getOrDefault*` methods; any other failure propagates.

### `Management\Service\SettingManagementService` (final)

`__construct(SettingCommandRepositoryInterface $commandRepo, SettingQueryRepositoryInterface $queryRepo, SettingValueTypeProviderInterface $typeProvider = new DefaultSettingValueTypeProvider())`.

| Method | Returns | Behavior |
|---|---|---|
| `getByKey(string $settingKey)` | `SettingDTO` | The full detail. Throws `SettingsNotFoundException` for a missing key. |
| `updateValue(UpdateSettingValueCommand $command)` | `void` | Checks in order: the setting exists (`SettingsNotFoundException`), it is editable (`SettingsInvalidArgumentException::keyNotEditable`), the value satisfies the declared type through the type provider (`SettingsInvalidArgumentException`); only then writes. A row that disappears between the check and the write raises `SettingsNotFoundException`. The declared type is never changed. |
| `list(int $page, int $perPage, ?string $globalSearch, array $columnFilters)` | `array{data: list<SettingListItemDTO>, pagination: array{page: int, per_page: int, total: int, filtered: int}}` | Delegates to the query repository; see the repository contract below. |
| `listAsKeyValue()` | `array<string, string>` | Every setting as `setting_key => setting_value`. |

The service performs no authorization, auditing or transaction handling.

### `Management\Command\UpdateSettingValueCommand` (final readonly)

`__construct(string $settingKey, string $settingValue)`. Public readonly properties `settingKey` and `settingValue`. Throws `SettingsInvalidArgumentException::emptyField('settingKey')` when the key is empty or whitespace only; any value, including the empty string, is accepted here.

### Value types

`Enum\SettingValueTypeEnum` (string-backed): `BOOL` (`'bool'`), `INT` (`'int'`), `STRING` (`'string'`), `DATE` (`'date'`), `DATETIME` (`'datetime'`). Methods: `label(): string`, `fromValue(string): self` (throws `\ValueError` for an unknown identifier), `all(): list<self>`, `values(): list<string>`.

`Management\Service\SettingValueTypeProviderInterface`: `all(): list<string>`, `isValid(string $type): bool`, `label(string $type): string`, `validate(string $value, string $type): void` (throws `SettingsInvalidArgumentException` for an unsupported type or a violating value).

`Management\Service\DefaultSettingValueTypeProvider` (final): the built-in types. `bool` accepts exactly `'0'` or `'1'`; `int` accepts an optional minus sign followed by digits only; `string` accepts anything; `date` and `datetime` accept any string PHP's `DateTimeImmutable` can parse, relative expressions such as `tomorrow` included, so the formats in the labels are guidance, not an enforced format. Matching of type identifiers is exact and case-sensitive.

### Repositories

`Repository\SettingQueryRepositoryInterface`:

- `findByKey(string $settingKey): ?SettingDTO`
- `list(int $page, int $perPage, ?string $globalSearch, array $columnFilters): array{...}`: one page ordered by identity ascending with `page`, `per_page`, `total` (every setting) and `filtered` (those matching the search and filters). Page and size are one-based and at least 1; values below 1 are rejected with `SettingsInvalidArgumentException` before any storage query. Which fields the search covers, how a whitespace-only search is handled and which column filters are supported are repository-dependent; an implementation may reject filters it does not support by throwing a `\LogicException`.
- `listAsKeyValue(): array<string, string>`

`Repository\SettingCommandRepositoryInterface`: `updateValue(UpdateSettingValueCommand $command): bool`, true when a setting with the command's key exists (even if the value was identical), false when none exists.

`Repository\Pdo\PdoSettingQueryRepository` and `Repository\Pdo\PdoSettingCommandRepository` (final): `__construct(PDO $pdo)`. They require a connection with `PDO::ERRMODE_EXCEPTION` and the table of `schema/settings.sql`; they open no transaction, do not mutate caller PDO attributes, and do not close the connection.

PDO query behavior:

- `PDO::ERRMODE_EXCEPTION` is verified before every read operation (`findByKey`, `list`, `listAsKeyValue`); any other or unverifiable error mode is rejected before SQL with `SettingsStorageException` (`SETTINGS_PDO_ERROR_MODE_REQUIRED`).
- `list()` delegates total count, filtered count, `ORDER BY id ASC`, and `LIMIT`/`OFFSET` execution to `Maatify\PhpPersistence\Pagination\Repository\PdoPaginator::paginate()` from the published [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) (`^1.1`) package. The search is a substring match (`LIKE`, wildcards not escaped) on the key or the administrator note, trimmed first, so null, the empty string and whitespace only apply no search; filters `id`, `is_admin_editable` and `value_type` are exact, `key` and `admin_note` are substrings, other filter keys are ignored; values are bound parameters. Any positive `$perPage` is honored (no silent 200 cap). A positive `$page` past the end (including `$page > 1` when `filtered === 0`) returns an empty `data` list with the requested `page` and counts. `$page < 1` or `$perPage < 1` is rejected before SQL with `SettingsInvalidArgumentException`.
- Direct reads (`findByKey`, `listAsKeyValue`) verify statement execution and result status fail-closed: `null` is returned only after a successful read with no matching row, and `[]` only after a successful empty `listAsKeyValue()` read. Stored rows are hydrated fail-closed: `id` must be an integer or pure decimal representation within `INT UNSIGNED` (`0..4294967295`), `is_admin_editable` must be `0`, `1`, `'0'`, or `'1'`, `admin_note` must be present and either `string` or `null` (a missing column is not treated as `null`), and all other columns must be present strings (`value_type` accepts any string including custom types; `setting_value` accepts `''`). Malformed rows raise `SettingsStorageException` (`SETTINGS_STORAGE_MALFORMED_ROW`) without leaking setting values.

PDO command behavior: the key is matched through the column collation; an identical value reports no changed row, so a second query confirms the key exists.

### DTOs

All final readonly and `JsonSerializable`, serializing with the snake_case column names. `SettingDTO`: `id`, `settingKey`, `settingValue`, `valueType`, `isAdminEditable`, `adminNote`, `createdAt`, `updatedAt`. `SettingListItemDTO`: the same without `createdAt`. `SettingCollectionDTO`: an ordered `IteratorAggregate` of `SettingListItemDTO` that serializes to the list of items. Timestamps are the database `DATETIME` strings as stored.

### Exceptions

`Exception\SettingsExceptionInterface` marks the package's exceptions (`SettingsNotFoundException`, `SettingsInvalidArgumentException`, `SettingsStorageException`); it is not implemented by `\PDOException`, by shared persistence exceptions such as `Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException`, by the `\ValueError` of `SettingValueTypeEnum::fromValue`, or by the `\LogicException` of the in-memory double.

- `Exception\SettingsNotFoundException` (HTTP 404 semantics through `maatify/exceptions`): `withKey(string $key)`.
- `Exception\SettingsInvalidArgumentException` (HTTP 400 semantics): `emptyField`, `keyNotEditable`, `invalidValueType`, `invalidValueForType`, `invalidPaginationPage`, `invalidPaginationPerPage`.
- `Exception\SettingsStorageException` (HTTP 500, `SYSTEM` category, unsafe for direct end-user exposure, through `SystemMaatifyException`): `unsupportedPdoErrorMode`, `statementFailed`, `malformedRow`, carrying settings-owned `Exception\SettingsStorageErrorCodeEnum` codes (`SETTINGS_PDO_ERROR_MODE_REQUIRED`, `SETTINGS_STORAGE_READ_FAILED`, `SETTINGS_STORAGE_MALFORMED_ROW`). Original `\PDOException` and shared persistence exceptions propagate unchanged without wrapping.

### Test support

`Testing\InMemorySettingValueService::make(array $settings = []): SettingValueService` and `Testing\InMemorySettingQueryRepository` (`array<string, string>` rows). Test aids for consumers, not runtime components: keys are compared exactly (case-sensitive); `findByKey` reports every setting as an editable `int` with identity 1 and empty timestamps; `list` enforces `$page >= 1` and `$perPage >= 1` (`SettingsInvalidArgumentException`), supports pagination and a substring search on the key only (null and the empty string apply no search, whitespace is compared as text), and rejects any column filter with a `\LogicException`.

## Operational Read

**Classification:** **IN SCOPE** — persisted runtime settings (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`, `id`, `created_at`, `updated_at`).

The existing read surfaces — `SettingManagementService::getByKey()`, `list()`, `listAsKeyValue()`, and `SettingValueService` getters — satisfy Operational Read directly (listing, global search, column filtering, total/filtered counts, and point lookups). The package intentionally adds no separate dashboard, reporting, or aggregate service layer and performs no Host table joins.

### Read workflow

```text
Caller input (key or page / perPage / globalSearch / columnFilters)
  -> Public service (SettingValueService or SettingManagementService)
  -> Query repository (PdoSettingQueryRepository; list() delegates to maatify/php-persistence PdoPaginator)
  -> Observable read result (SettingDTO, SettingListItemDTO page + counts, key-value map, or typed scalar)
```

### Trust, transaction, and snapshot boundaries

- **Trust boundary:** reads perform no authorization, auditing, caching, or mutation; callers gate administrative listing and lookups in the Host application.
- **Transaction ownership & snapshot semantics:** the repository never opens, commits, or rolls back a transaction and makes no shared snapshot guarantee across the separate total count, filtered count, and data queries executed by `list()`. Callers that require a consistent snapshot across counts and page rows own the transaction and isolation level on their PDO connection (for example, InnoDB `REPEATABLE READ` with consistent nonlocking reads, per the published [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) contract).

### Read failure table

| Failure condition | Exception | Marker / code | Fallback in `getOrDefault*` |
|---|---|---|---|
| Key does not exist (successful empty read) | `SettingsNotFoundException` (`getValue*`/`getByKey`) or `null` (`findByKey`) | `SettingsExceptionInterface` (404) | Returns `$default` |
| `list()` with `$page < 1` or `$perPage < 1` | `SettingsInvalidArgumentException` | `SettingsExceptionInterface` (400) | N/A |
| PDO connection not in `PDO::ERRMODE_EXCEPTION` (or unverifiable) | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_PDO_ERROR_MODE_REQUIRED` (500) | Never falls back; propagates |
| Non-throwing PDO statement failure or unconfirmed SQLSTATE (`!== '00000'`) on direct reads (`findByKey`, `listAsKeyValue`) | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_STORAGE_READ_FAILED` (500) | Never falls back; propagates |
| Malformed stored row in direct reads or `list()` settings mapper (missing column, invalid `id` or `is_admin_editable`, wrong column type) | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_STORAGE_MALFORMED_ROW` (500) | Never falls back; propagates |
| Database driver error in `PDO::ERRMODE_EXCEPTION` | `\PDOException` (unchanged) | Not `SettingsExceptionInterface` | Never falls back; propagates |
| Statement or result failure managed by `PdoPaginator` inside `list()` | `PaginationExecutionException` (unchanged; follows shared [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) contract) | Not `SettingsExceptionInterface` | N/A |
| Column filter passed to `InMemorySettingQueryRepository::list()` | `\LogicException` (unchanged) | Not `SettingsExceptionInterface` | N/A |

## Security and trust boundaries

- The package trusts its caller: whoever can call `SettingManagementService::updateValue` can change every editable setting. Authorization, auditing and rate limiting belong to the Host.
- All values and filters are bound as PDO parameters; the table name is fixed. The `LIKE` wildcards of a search text are not escaped.
- Settings are configuration, not a secrets store; the database holds them in plain text.
- The package makes no HTTP requests or other external integrations beyond the configured database connection (PDO may reach the database server over TCP), and reads no files at runtime.

## Verification

The commands that prove this contract, with what each verifies and their CI mapping, are in the README "Development" section. Behavior documented here is pinned by the Unit suite, by integration tests against a real MariaDB, and by the Consumer Verification Harness.

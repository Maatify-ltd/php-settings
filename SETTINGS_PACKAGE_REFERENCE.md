# Settings Package Reference

The canonical reference for the stable public, runtime and behavioral contract of `maatify/php-settings`, including the complete Public Runtime API inventory. For workflows see the [Usage Guide](docs/guides/USAGE_GUIDE.md); for an overview see the [README](README.md).

## Publication status

This artifact describes the release candidate `1.0.0-rc.1` (intended for `1.0.0`). Publication State at qualification: `1.0.0-rc.1` is `unpublished` — no SemVer release (`1.0.0-rc.1` or Stable) is externally resolvable or installable yet, and no Stable support line is established. At qualification, Packagist exposes only the `dev-main` development branch reference, which is development availability rather than a published SemVer release. After a SemVer release is published, the live default-branch reference reports the verified status of the exact version it names.

## Source topology

Single Capability with a Management and a Consumer use case. Namespace root `Maatify\Settings\`, mapped to `src/`:

```text
Consumer/Service/       SettingValueService
DTO/                    SettingDTO, SettingListItemDTO, SettingCollectionDTO
Enum/                   SettingValueTypeEnum
Exception/              SettingsExceptionInterface, SettingsNotFoundException, SettingsInvalidArgumentException, SettingsStorageException, SettingsStorageErrorCodeEnum
Management/Command/     UpdateSettingValueCommand
Management/Service/     SettingManagementService, SettingValueTypeProviderInterface, DefaultSettingValueTypeProvider
Repository/             SettingQueryRepositoryInterface, SettingCommandRepositoryInterface, GuardedSettingCommandRepositoryInterface
Repository/Pdo/         PdoSettingQueryRepository, PdoSettingCommandRepository
Testing/                InMemorySettingValueService, InMemorySettingQueryRepository
```

The package ships no container or framework bindings; the consumer constructs the services (see the README Quick Usage).

Internal implementation classes marked `@internal` (specifically `Repository\Pdo\PdoSettingRowHydrator` and `Repository\Pdo\PdoGuardedWriteExecutor`) are excluded from the Public Runtime API inventory and are not part of the supported consumer contract.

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
| `updateValue(UpdateSettingValueCommand $command)` | `void` | Checks in order: the setting exists (`SettingsNotFoundException`), it is editable (`SettingsInvalidArgumentException::keyNotEditable`), the value satisfies the declared type through the type provider (`SettingsInvalidArgumentException`); only then writes. When `$commandRepo` implements `GuardedSettingCommandRepositoryInterface` (as the official `PdoSettingCommandRepository` does), the locking read, validation callback, and guarded `UPDATE` execute atomically inside one transactional scope without consulting `$queryRepo`. For custom `SettingCommandRepositoryInterface` implementations that do not implement the optional guarded interface, the legacy `$queryRepo->findByKey()` then `$commandRepo->updateValue()` sequence is preserved, and a row disappearing between check and write raises `SettingsNotFoundException`. The declared type is never changed. |
| `list(int $page, int $perPage, ?string $globalSearch, array $columnFilters)` | `array{data: list<SettingListItemDTO>, pagination: array{page: int, per_page: int, total: int, filtered: int}}` | Delegates to the query repository; see the repository contract below. |
| `listAsKeyValue()` | `array<int\|string, string>` | Every setting as `setting_key => setting_value`. Because the result is a native PHP array, canonical integer string keys (such as `'1'`) become `int` array keys while non-canonical numeric strings (such as `'01'`) remain `string` keys; entry order is unspecified unless guaranteed by the repository. |

The service performs no authorization or auditing. Transaction ownership for writes belongs to the configured command repository (see the Write Workflow, Ownership & Failure Contract below).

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
- `listAsKeyValue(): array<int|string, string>` — every setting as `setting_key => setting_value`. Under PHP array semantics, canonical integer string keys (such as `'1'`) become `int` array keys while `'01'` remains a `string` key; entry order is unspecified in SQL (no `ORDER BY`).

`Repository\SettingCommandRepositoryInterface`: `updateValue(UpdateSettingValueCommand $command): bool`, `true` only on confirmed matched write success (including an identical-value no-op), `false` only for a confirmed missing key; any failure propagates its throwable unchanged. Transaction ownership and durability depend on the implementation (see `PdoSettingCommandRepository` and `lastSettlement()` for the official PDO contract).

`Repository\GuardedSettingCommandRepositoryInterface` (optional additive extension of `SettingCommandRepositoryInterface`): `updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool`. Locks the target row, passes the locked `SettingDTO` to `$validate` (`callable(SettingDTO): void`), and updates only `setting_value` when validation succeeds. Custom `SettingCommandRepositoryInterface` implementations are not required to implement this interface; `SettingManagementService` dispatches to it automatically when available and preserves legacy read-then-write delegation otherwise. The `$validate` callback must perform pure validation only (no SQL or I/O on the connection, no reentrant calls into the repository, no transaction control, and no external side effects).

`Repository\Pdo\PdoSettingQueryRepository` (final): `__construct(PDO $pdo)`. Requires a connection with `PDO::ERRMODE_EXCEPTION` and the table of `schema/settings.sql`; opens no transaction, does not mutate caller PDO attributes, and does not close the connection.

`Repository\Pdo\PdoSettingCommandRepository` (final, implements `GuardedSettingCommandRepositoryInterface`): `__construct(PDO $pdo, ?string $schema = null)`. When an explicit trusted `$schema` is supplied, it is validated at construction (invalid syntax raises `InvalidTransactionConfigurationException` at construction, not as a write receipt) and used by both `updateValue()` and `updateValueGuarded()`; when omitted (`null`), `updateValue()` resolves the active schema via `SELECT DATABASE()` per call (never cached) and `updateValueGuarded()` targets the active connection's unqualified `maa_settings_settings` table. Also exposes `lastSettlement(): MatchedMutationSettlementDTO|TransactionAttemptSettlementDTO|null` for reading the immutable shared settlement receipt of the most recent write invocation without I/O. Does not mutate caller PDO attributes or session variables, and does not close the connection.

PDO query behavior:

- `PDO::ERRMODE_EXCEPTION` is verified before every read operation (`findByKey`, `list`, `listAsKeyValue`); any other or unverifiable error mode is rejected before SQL with `SettingsStorageException` (`SETTINGS_PDO_ERROR_MODE_REQUIRED`).
- `list()` delegates total count, filtered count, `ORDER BY id ASC`, and `LIMIT`/`OFFSET` execution to `Maatify\PhpPersistence\Pagination\Repository\PdoPaginator::paginate()` from the published [`maatify/php-persistence`](https://github.com/Maatify-ltd/php-persistence) (`^1.1`) package. The search is a substring match (`LIKE`, wildcards not escaped) on the key or the administrator note, trimmed first, so null, the empty string and whitespace only apply no search; filters `id`, `is_admin_editable` and `value_type` are exact, `key` and `admin_note` are substrings, other filter keys are ignored; values are bound parameters. Any positive `$perPage` is honored (no silent 200 cap). A positive `$page` past the end (including `$page > 1` when `filtered === 0`) returns an empty `data` list with the requested `page` and counts. `$page < 1` or `$perPage < 1` is rejected before SQL with `SettingsInvalidArgumentException`.
- Direct reads (`findByKey`, `listAsKeyValue`) verify statement execution and result status fail-closed: `null` is returned only after a successful read with no matching row, and `[]` only after a successful empty `listAsKeyValue()` read. Hydration is fail-closed per read surface over each surface's required hydrated columns: detail rows (`findByKey` -> `SettingDTO`, 8 hydrated columns) require `id`, `setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`, `created_at`, and `updated_at`, while list rows (`list` -> `SettingListItemDTO`, 7 hydrated columns; `created_at` is not validated by the list hydrator even though `list()` selects `*`) require the same columns except `created_at`. On those hydrated columns, `id` must be an integer or pure decimal representation within `INT UNSIGNED` (`0..4294967295`), `is_admin_editable` must be exact `0`, `1`, `'0'`, or `'1'`, `admin_note` must be present as `string` or `null` (a missing column is not treated as `null`), and the remaining required/hydrated columns must be present strings (`value_type` accepts any string including custom types; `setting_value` accepts `''`; `created_at` on detail and `updated_at` on both are preserved as stored strings without format parsing). Key-value map reads (`listAsKeyValue`) read and fail-closed validate only `setting_key` and `setting_value` (unread columns are not inspected), and follow native PHP array key semantics (`'1'` -> `int` key `1`, `'01'` -> `string` key `'01'`) with no `ORDER BY`. Malformed rows raise `SettingsStorageException` (`SETTINGS_STORAGE_MALFORMED_ROW`) without leaking setting values.

PDO command behavior:

- `updateValue()` (low-level direct write, no editability or value-type enforcement) verifies `PDO::ERRMODE_EXCEPTION`, uses the explicit trusted `$schema` from construction or resolves the active schema via `SELECT DATABASE()` per call when omitted (validating SQLSTATE `00000`, single-row EOF, cursor release, and SQL identifier syntax; never caching across calls), and delegates to a fresh `Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt::runByIdentity()` with `SafeMatchedIdentityMutationPlan` on `maa_settings_settings` (`setting_key` as `MatchedMutationIdentityDomain::text()`, writable column `setting_value`). The key is matched through the column collation without casting or case-folding. Returns `true` for a matched row (including an identical-value no-op, which leaves `updated_at` untouched) and `false` only for a confirmed missing key after settlement.
- `updateValueGuarded()` (used automatically by `SettingManagementService::updateValue()`) verifies `PDO::ERRMODE_EXCEPTION` and runs inside a fresh `Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt::runWithDecision()` scope against the explicit trusted `$schema`.`maa_settings_settings` when `$schema` was supplied at construction, or the active connection's unqualified `maa_settings_settings` table when omitted: verifies strict SQL mode (`STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`), executes `SELECT ... WHERE setting_key = :setting_key FOR UPDATE` with fail-closed hydration (`PdoSettingRowHydrator`), EOF and cursor release, invokes `$validate($setting)` against the locked `SettingDTO`, and executes a guarded `UPDATE` of `setting_value` only, matched by `id`, `setting_key`, `is_admin_editable`, and exact case-sensitive `value_type`. On a zero-row `UPDATE`, a locking current-read PK readback (`SELECT ... WHERE id = :id FOR UPDATE`, matching the consistency rule below) confirms the locked row still matches every predicate and already holds the requested value rather than reading an older MVCC snapshot; any contradiction raises `SettingsStorageException` (`SETTINGS_STORAGE_WRITE_FAILED`). Confirmed absence discards the local scope without calling `$validate` and returns `false`.
- `lastSettlement()` returns the actual shared `MatchedMutationSettlementDTO` (from `updateValue()`) or `TransactionAttemptSettlementDTO` (from `updateValueGuarded()`) of the most recent completed write, or `null` before any write, while a write is in progress, or if a write failed before the shared attempt ran. Reentrant writes on the same repository instance are rejected before resetting `$lastSettlement` with `SettingsStorageException` (`SETTINGS_REENTRANT_WRITE_REJECTED`). `null` is never clearance to assume connection health.

### DTOs

All final readonly and `JsonSerializable`, serializing with the snake_case column names. `SettingDTO`: `id`, `settingKey`, `settingValue`, `valueType`, `isAdminEditable`, `adminNote`, `createdAt`, `updatedAt`. `SettingListItemDTO`: the same without `createdAt`. `SettingCollectionDTO`: an ordered `IteratorAggregate` of `SettingListItemDTO` that serializes to the list of items. Timestamps are the database `DATETIME` strings as stored.

### Exceptions

`Exception\SettingsExceptionInterface` marks the package's exceptions (`SettingsNotFoundException`, `SettingsInvalidArgumentException`, `SettingsStorageException`). Membership in this marker depends on the actual throwable class, not its origin: a custom `SettingValueTypeProviderInterface` that throws `SettingsInvalidArgumentException` (recommended in the Usage Guide) or any other `SettingsExceptionInterface` exception still implements `SettingsExceptionInterface`, whereas an independent custom throwable (such as `\RuntimeException`) propagates unchanged without wrapping and does not implement it. The marker is never implemented by `\PDOException`, by shared persistence exceptions implementing `Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface` (such as `PaginationExecutionException`, `InvalidTransactionConfigurationException`, `MatchedMutationExecutionException`, and `TransactionExecutionException`), by the `\ValueError` of `SettingValueTypeEnum::fromValue`, or by the `\LogicException` of the in-memory double.

- `Exception\SettingsNotFoundException` (HTTP 404 semantics through `maatify/exceptions`): `withKey(string $key)`.
- `Exception\SettingsInvalidArgumentException` (HTTP 400 semantics): `emptyField`, `keyNotEditable`, `invalidValueType`, `invalidValueForType`, `invalidPaginationPage`, `invalidPaginationPerPage`.
- `Exception\SettingsStorageException` (HTTP 500, `SYSTEM` category, unsafe for direct end-user exposure, through `SystemMaatifyException`): `unsupportedPdoErrorMode`, `statementFailed`, `malformedRow`, `writeStatementFailed`, `writeGuardContradiction`, `strictSqlModeRequired`, `schemaResolutionFailed`, `reentrantWrite`, carrying settings-owned `Exception\SettingsStorageErrorCodeEnum` codes (`SETTINGS_PDO_ERROR_MODE_REQUIRED`, `SETTINGS_STORAGE_READ_FAILED`, `SETTINGS_STORAGE_MALFORMED_ROW`, `SETTINGS_STORAGE_WRITE_FAILED`, `SETTINGS_STRICT_SQL_MODE_REQUIRED`, `SETTINGS_SCHEMA_RESOLUTION_FAILED`, `SETTINGS_REENTRANT_WRITE_REJECTED`). Original `\PDOException`, shared persistence exceptions, and custom type-provider throwables propagate unchanged without wrapping.

### Test support

`Testing\InMemorySettingValueService::make(array $settings = []): SettingValueService` and `Testing\InMemorySettingQueryRepository` (`array<string, string>` string-keyed test rows). Test aids for consumers, not runtime components or general substitutes for `PdoSettingQueryRepository` (keys outside the `array<string, string>` input contract are not promised): keys are compared exactly (case-sensitive); `findByKey` reports every setting as an editable `int` with identity 1 and empty timestamps; `list` enforces `$page >= 1` and `$perPage >= 1` (`SettingsInvalidArgumentException`), supports pagination and a substring search on the key only (null and the empty string apply no search, whitespace is compared as text), and rejects any column filter with a `\LogicException`.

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

## Write Workflow, Ownership & Failure Contract

### Write workflows

1. **Guarded management write (official PDO path):**
   `SettingManagementService::updateValue($command)` -> `PdoSettingCommandRepository::updateValueGuarded($command, $validate)` -> fresh `PdoTransactionAttempt::runWithDecision()` -> strict SQL mode check -> `SELECT ... FOR UPDATE` + fail-closed hydration -> pure validation callback (editability, then `SettingValueTypeProviderInterface::validate()`) -> guarded `UPDATE` on `setting_value` only -> settlement (`apply(true)` or `discard(false)`). `$queryRepo` is not consulted for the write decision.
2. **Direct low-level write (`PdoSettingCommandRepository::updateValue()`):**
   Verifies `PDO::ERRMODE_EXCEPTION`, resolves schema (`SELECT DATABASE()` or explicit constructor `$schema`), and delegates to a fresh `PdoSafeMatchedMutationAttempt::runByIdentity()`. Does not enforce editability or value-type rules.
3. **Custom non-guarded command repository (`SettingCommandRepositoryInterface` without `GuardedSettingCommandRepositoryInterface`):**
   `SettingManagementService::updateValue()` preserves the legacy sequence (`$queryRepo->findByKey()` -> editability check -> `$typeProvider->validate()` -> `$commandRepo->updateValue()`). The official atomic write guarantee applies only to `PdoSettingCommandRepository`; custom repositories remain supported as-is, and the consuming Host is responsible for providing equivalent serialization, transaction, or locking guarantees across its own query and command implementations.

### Connection prerequisites, ownership, and settlement

- **PDO operational prerequisites (operational delta for `PdoSettingCommandRepository`):** callers must supply an eligible native `PDO` or `Pdo\Mysql` (`mysql` driver, non-persistent, default statement class, `PDO::ERRMODE_EXCEPTION`, `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false` at construction), running on a strict SQL session (`STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`), InnoDB `READ COMMITTED` or `REPEATABLE READ` read-write mode, `foreign_key_checks=1`, `unique_checks=1`, and serialized single-owner use without switching schema or session state mid-operation. The library never mutates PDO attributes or session settings and never falls back to an unguarded write when a precondition is violated.
- **Owned vs caller-owned transactions:** on an eligible idle connection with server autocommit enabled, the write owns one bounded transaction (committed or rolled back explicitly without chain or release). Inside an active caller-owned transaction, the write joins via an operation savepoint and never ends the outer transaction; a successful return means the change is **pending** in the Host transaction (not durable until the Host commits), and a local refusal/failure undoes only the local savepoint without rolling back unrelated prior Host work when local undo is confirmed.
- **No-op vs changed vs missing:** a normal `void` return from `SettingManagementService::updateValue()` (or `true` from `PdoSettingCommandRepository`) confirms only that the write settled — it does not by itself mean durable (inside a caller-owned outer transaction it is `PendingHost` until the Host commits) nor that a row changed. An identical value succeeds as a no-op and leaves `updated_at` unchanged; a different value refreshes `updated_at`; only a confirmed missing key returns `false` (and raises `SettingsNotFoundException` in `SettingManagementService`). On a zero-row guarded `UPDATE`, the readback uses a locking current read (`SELECT ... FOR UPDATE`) on the primary key so caller-owned `REPEATABLE READ` transactions with an older MVCC snapshot evaluate the current locked row rather than a stale snapshot. Works identically under both `Pdo\Mysql::ATTR_FOUND_ROWS => false` and `true`.
- **Inspecting settlement before further SQL:** even when calling `SettingManagementService::updateValue()`, keep a reference to `PdoSettingCommandRepository` and inspect `$commandRepo->lastSettlement()` after every return or throw before issuing any further SQL on the PDO (including reading persisted state, ending an outer transaction, or running cleanup). Because the original domain or driver throwable is preserved unchanged even if cleanup fails, catching a domain exception alone is never clearance — only the receipt proves whether rollback or savepoint undo was confirmed:
  - `TransactionAttemptHostActionEnum::StopAndReconcileConnection` or `MatchedMutationDispositionEnum::DiscardRequired`: stop all SQL and activity on this PDO and any alias immediately; do not issue rollback, retry, or fallback; retire/reconcile the connection in the Host.
  - `TransactionAttemptHostActionEnum::ResolveHostScope`: the same session was observed; the Host must resolve its own enclosing transaction scope before sending further SQL.
  - `MatchedMutationDispositionEnum::NoAccess` or `null` from `lastSettlement()`: never clearance to assume connection health.
  - No atomicity guarantee is claimed for ineligible connections, non-transactional effects, or concurrent raw alias activity.

### Write failure table

| Failure condition | Exception | Marker / code |
|---|---|---|
| Key does not exist (confirmed absence) | `SettingsNotFoundException` (`SettingManagementService`) or `false` (`PdoSettingCommandRepository`) | `SettingsExceptionInterface` (404) / `bool` |
| Setting is not admin-editable (`is_admin_editable = 0`) | `SettingsInvalidArgumentException::keyNotEditable` | `SettingsExceptionInterface` (400) |
| Value violates declared type or type is unknown to default provider (or custom provider throws `SettingsInvalidArgumentException`) | `SettingsInvalidArgumentException` | `SettingsExceptionInterface` (400) |
| Custom `SettingValueTypeProviderInterface` throws another `SettingsExceptionInterface` or an independent non-settings throwable | Provider throwable (unchanged, no wrapping) | `SettingsExceptionInterface` only if thrown class implements it; otherwise provider-defined type |
| PDO connection not in `PDO::ERRMODE_EXCEPTION` (or unverifiable) | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_PDO_ERROR_MODE_REQUIRED` (500) |
| Session not in strict SQL mode (`updateValueGuarded`) | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_STRICT_SQL_MODE_REQUIRED` (500) |
| Active schema cannot be resolved or is not a valid SQL identifier (`updateValue`) | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_SCHEMA_RESOLUTION_FAILED` (500) |
| Reentrant write on the same `PdoSettingCommandRepository` instance | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_REENTRANT_WRITE_REJECTED` (500) |
| Non-throwing write statement/cursor failure or guarded `UPDATE` contradiction | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_STORAGE_WRITE_FAILED` (500) |
| Malformed stored row during guarded locking read or readback | `SettingsStorageException` | `SettingsExceptionInterface` / `SETTINGS_STORAGE_MALFORMED_ROW` (500) |
| Invalid explicit `$schema` at `PdoSettingCommandRepository::__construct()` (construction-time; no write receipt) or ineligible connection, non-strict mode on `updateValue`, or invalid ownership state | `InvalidTransactionConfigurationException` (unchanged) | Not `SettingsExceptionInterface` (`PhpPersistenceExceptionInterface`) |
| Unconfirmed matched mutation or transaction execution/settlement | `MatchedMutationExecutionException` / `TransactionExecutionException` (unchanged) | Not `SettingsExceptionInterface` (`PhpPersistenceExceptionInterface`) |
| Database driver error (e.g. value longer than 255 characters in strict mode) | `\PDOException` (unchanged) | Not `SettingsExceptionInterface` |

## Security and trust boundaries

- The package trusts its caller: whoever can call `SettingManagementService::updateValue` can change every editable setting. Authorization, auditing and rate limiting belong to the Host.
- All values and filters are bound as PDO parameters; the table name is fixed. The `LIKE` wildcards of a search text are not escaped.
- Settings are configuration, not a secrets store; the database holds them in plain text.
- The package makes no HTTP requests or other external integrations beyond the configured database connection (PDO may reach the database server over TCP), and reads no files at runtime.

## Verification

The commands that prove this contract, with what each verifies and their CI mapping, are in the README "Development" section. Behavior documented here is pinned by the Unit suite, by integration tests against a real MariaDB, and by the Consumer Verification Harness.

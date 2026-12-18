<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository\Pdo;

use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\DTO\SettingListItemDTO;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Repository\SettingQueryRepositoryInterface;
use PDO;
use PDOStatement;

/**
 * MySQL/MariaDB implementation of {@see SettingQueryRepositoryInterface} over a caller-supplied
 * PDO connection and the `maa_settings_settings` table of `schema/settings.sql`.
 *
 * Every read operation requires the caller's PDO connection to have `PDO::ATTR_ERRMODE` set to
 * `PDO::ERRMODE_EXCEPTION` (verified before running SQL without mutating the connection). Stored
 * rows are hydrated fail-closed: missing required columns or invalid column representations raise
 * {@see SettingsStorageException} instead of fabricating defaults. Paginated listing delegates
 * count/order/limit/offset execution to {@see PdoPaginator::paginate()}. Total count, filtered
 * count, and data queries run as separate reads; the repository opens no transaction and provides
 * no shared snapshot guarantee (callers needing a consistent snapshot own the transaction and
 * isolation level on their connection).
 */
final class PdoSettingQueryRepository implements SettingQueryRepositoryInterface
{
    private readonly PdoPaginator $paginator;
    private readonly PaginationConfig $paginationConfig;
    private readonly PdoSettingRowHydrator $hydrator;

    /**
     * @param PDO $pdo connection to the database that holds the settings table; must use `PDO::ERRMODE_EXCEPTION`
     */
    public function __construct(private readonly PDO $pdo)
    {
        $this->paginator = new PdoPaginator();
        $this->paginationConfig = new PaginationConfig(
            sortWhitelist: new SortWhitelist(['id' => 'id']),
            defaultSortBy: 'id',
            defaultSortDirection: SortDirectionEnum::Asc,
            tieBreakerSortBy: 'id',
            tieBreakerDirection: SortDirectionEnum::Asc,
            defaultPerPage: 20,
            minPerPage: 1,
            maxPerPage: PHP_INT_MAX,
        );
        $this->hydrator = new PdoSettingRowHydrator();
    }

    /**
     * Finds one setting by key; the key is matched through the key column's collation, which is
     * case-insensitive for the shipped schema.
     *
     * Returns `null` only after a successful read with no matching row.
     *
     * @throws SettingsStorageException when `PDO::ERRMODE_EXCEPTION` is not active, a statement fails without throwing, or the stored row is malformed
     * @throws \PDOException            when the database driver throws on prepare, execute, or fetch
     */
    public function findByKey(string $settingKey): ?SettingDTO
    {
        $this->assertExceptionErrorMode();

        $stmt = $this->pdo->prepare('SELECT * FROM `maa_settings_settings` WHERE `setting_key` = :setting_key LIMIT 1');
        if ($stmt === false) {
            throw SettingsStorageException::statementFailed('findByKey', 'prepare');
        }

        if (! $stmt->execute(['setting_key' => $settingKey])) {
            throw SettingsStorageException::statementFailed('findByKey', 'execute');
        }

        /** @var mixed $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertStatementSucceeded($stmt, 'findByKey', 'fetch');

        if ($row === false) {
            return null;
        }

        if (! is_array($row)) {
            throw SettingsStorageException::statementFailed('findByKey', 'fetch');
        }

        /** @var array<int|string, mixed> $row */
        return $this->hydrator->hydrateDetail($row);
    }

    /**
     * Returns one page of settings ordered by `id` ascending, with total and filtered counts.
     *
     * Delegates pagination execution to {@see PdoPaginator::paginate()} while preserving the
     * settings pagination contract: `total` counts every setting, `filtered` counts those matching
     * the search and filters, and a positive page beyond the last page returns an empty `data`
     * list with the requested `page` and counts. The search is a substring match (`LIKE`) on the
     * key or the administrator note; `key` and `admin_note` filters are substring matches too,
     * `id`, `is_admin_editable` and `value_type` are exact. `LIKE` wildcards typed by the caller
     * are not escaped.
     *
     * @param int                         $page          one-based page number; must be at least 1
     * @param int                         $perPage       page size; must be at least 1
     * @param string|null                 $globalSearch  text matched in the key or note; it is trimmed first, so null, the empty string and a whitespace-only string apply no search
     * @param array<string, string|int>   $columnFilters combined with AND; unrecognized keys are ignored
     * @return array{data: list<SettingListItemDTO>, pagination: array{page: int, per_page: int, total: int, filtered: int}}
     *
     * @throws SettingsInvalidArgumentException when `$page < 1` or `$perPage < 1`
     * @throws SettingsStorageException         when `PDO::ERRMODE_EXCEPTION` is not active or a stored row is malformed
     * @throws PaginationExecutionException     when the shared paginator detects a statement or result failure
     * @throws \PDOException                    when the database driver throws
     */
    public function list(int $page, int $perPage, ?string $globalSearch, array $columnFilters): array
    {
        if ($page < 1) {
            throw SettingsInvalidArgumentException::invalidPaginationPage($page);
        }

        if ($perPage < 1) {
            throw SettingsInvalidArgumentException::invalidPaginationPerPage($perPage);
        }

        $this->assertExceptionErrorMode();

        $where = [];
        /** @var array<string, string|int> $params */
        $params = [];

        if ($globalSearch !== null && trim($globalSearch) !== '') {
            $like = '%' . trim($globalSearch) . '%';
            $where[] = '(`setting_key` LIKE :global_key OR `admin_note` LIKE :global_note)';
            $params['global_key'] = $like;
            $params['global_note'] = $like;
        }

        if (isset($columnFilters['id'])) {
            $where[] = '`id` = :id';
            $params['id'] = (int) $columnFilters['id'];
        }

        if (isset($columnFilters['key'])) {
            $where[] = '`setting_key` LIKE :key';
            $params['key'] = '%' . $columnFilters['key'] . '%';
        }

        if (isset($columnFilters['admin_note'])) {
            $where[] = '`admin_note` LIKE :admin_note';
            $params['admin_note'] = '%' . $columnFilters['admin_note'] . '%';
        }

        if (isset($columnFilters['is_admin_editable'])) {
            $where[] = '`is_admin_editable` = :is_admin_editable';
            $params['is_admin_editable'] = (int) $columnFilters['is_admin_editable'];
        }

        if (isset($columnFilters['value_type'])) {
            $where[] = '`value_type` = :value_type';
            $params['value_type'] = $columnFilters['value_type'];
        }

        $whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';

        $descriptor = new PdoPaginationQueryDescriptor(
            totalSql: 'SELECT COUNT(*) FROM `maa_settings_settings`',
            totalParams: [],
            filteredCountSql: 'SELECT COUNT(*) FROM `maa_settings_settings`' . $whereSql,
            filteredCountParams: $params,
            dataSql: 'SELECT * FROM `maa_settings_settings`' . $whereSql,
            dataParams: $params,
        );

        $result = $this->paginator->paginate(
            pdo: $this->pdo,
            query: $descriptor,
            request: new PageRequest(page: $page, perPage: $perPage),
            config: $this->paginationConfig,
            mapper: fn(array $row): SettingListItemDTO => $this->hydrator->hydrateListItem($row),
        );

        return [
            'data' => $result->page === $page ? $result->data : [],
            'pagination' => [
                'page' => $page,
                'per_page' => $result->perPage,
                'total' => $result->total,
                'filtered' => $result->filtered,
            ],
        ];
    }

    /**
     * Returns every setting as a `setting_key => setting_value` map without an `ORDER BY` clause
     * (entry order is unspecified).
     *
     * Entries are assigned into a native PHP array (`$result[$key] = $value`), so canonical integer
     * string keys (such as `'1'`) become `int` array keys under PHP array semantics while
     * non-canonical numeric strings (such as `'01'`) remain `string` keys.
     *
     * Returns `[]` only after a successful read with zero rows; only `setting_key` and
     * `setting_value` are read and hydrated fail-closed (unread columns are not validated).
     *
     * @return array<int|string, string>
     *
     * @throws SettingsStorageException when `PDO::ERRMODE_EXCEPTION` is not active, the statement fails without throwing, or a stored row is malformed
     * @throws \PDOException            when the database driver throws
     */
    public function listAsKeyValue(): array
    {
        $this->assertExceptionErrorMode();

        $stmt = $this->pdo->query('SELECT `setting_key`, `setting_value` FROM `maa_settings_settings`');
        if ($stmt === false) {
            throw SettingsStorageException::statementFailed('listAsKeyValue', 'query');
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $this->assertStatementSucceeded($stmt, 'listAsKeyValue', 'fetchAll');

        $result = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw SettingsStorageException::statementFailed('listAsKeyValue', 'fetchAll');
            }

            /** @var array<int|string, mixed> $row */
            [$key, $value] = $this->hydrator->hydrateKeyValueEntry($row);
            $result[$key] = $value;
        }

        return $result;
    }

    private function assertExceptionErrorMode(): void
    {
        $mode = $this->pdo->getAttribute(PDO::ATTR_ERRMODE);

        if ($mode !== PDO::ERRMODE_EXCEPTION) {
            $reason = is_int($mode)
                ? 'got mode ' . $mode
                : 'error mode could not be verified';

            throw SettingsStorageException::unsupportedPdoErrorMode($reason);
        }
    }

    /**
     * Requires exact SQLSTATE `'00000'` after direct statement fetches so a non-throwing driver
     * failure raises {@see SettingsStorageException} instead of being mistaken for a missing row
     * or an empty table.
     *
     * @throws SettingsStorageException when the statement did not complete with SQLSTATE `'00000'`
     */
    private function assertStatementSucceeded(PDOStatement $stmt, string $operation, string $stage): void
    {
        if ($stmt->errorCode() !== '00000') {
            throw SettingsStorageException::statementFailed($operation, $stage);
        }
    }
}

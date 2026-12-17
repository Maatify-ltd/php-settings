<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository\Pdo;

use Maatify\Settings\Repository\SettingQueryRepositoryInterface;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\DTO\SettingListItemDTO;
use PDO;

/**
 * MySQL/MariaDB implementation of {@see SettingQueryRepositoryInterface} over a caller-supplied
 * PDO connection and the `maa_settings_settings` table of `schema/settings.sql`.
 *
 * Rows are hydrated defensively: a column that comes back with an unexpected type falls back to an
 * empty string, 0, false or null instead of failing. The connection must use
 * `PDO::ERRMODE_EXCEPTION` for database failures to surface as exceptions; the repository opens no
 * transaction and does not close the connection.
 */
final class PdoSettingQueryRepository implements SettingQueryRepositoryInterface
{
    /**
     * @param PDO $pdo connection to the database that holds the settings table
     */
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Finds one setting by key; the key is matched through the key column's collation, which is
     * case-insensitive for the shipped schema.
     */
    public function findByKey(string $settingKey): ?SettingDTO
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `maa_settings_settings` WHERE `setting_key` = :setting_key LIMIT 1');
        $stmt->execute(['setting_key' => $settingKey]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return $this->hydrateDetail($row);
    }

    /**
     * Returns one page of settings ordered by `id` ascending, with total and filtered counts.
     *
     * `total` counts every setting; `filtered` counts those matching the search and filters. The
     * search is a substring match (`LIKE`) on the key or the administrator note; `key` and
     * `admin_note` filters are substring matches too, `id`, `is_admin_editable` and `value_type`
     * are exact. `LIKE` wildcards typed by the caller are not escaped. An out-of-range page returns
     * an empty `data` list. A page below 1 produces a negative offset, which the database rejects:
     * callers pass one-based pages.
     *
     * @param int                         $page          one-based page number
     * @param int                         $perPage       page size
     * @param string|null                 $globalSearch  text matched in the key or note; it is trimmed first, so null, the empty string and a whitespace-only string apply no search
     * @param array<string, string|int>   $columnFilters combined with AND; unrecognized keys are ignored
     * @return array{data: list<SettingListItemDTO>, pagination: array{page: int, per_page: int, total: int, filtered: int}}
     *
     * @throws \RuntimeException when a count statement cannot be run and the connection does not throw (silent error mode)
     */
    public function list(int $page, int $perPage, ?string $globalSearch, array $columnFilters): array
    {
        $stmtTotal = $this->pdo->query('SELECT COUNT(*) FROM `maa_settings_settings`');
        if ($stmtTotal === false) {
            throw new \RuntimeException('Failed to count settings');
        }
        $total = (int) $stmtTotal->fetchColumn();

        $where  = [];
        $params = [];

        if ($globalSearch !== null && trim($globalSearch) !== '') {
            $like = '%' . trim($globalSearch) . '%';
            $where[]              = '(`setting_key` LIKE :global_key OR `admin_note` LIKE :global_note)';
            $params['global_key'] = $like;
            $params['global_note'] = $like;
        }

        if (isset($columnFilters['id'])) {
            $where[]      = '`id` = :id';
            $params['id'] = (int) $columnFilters['id'];
        }

        if (isset($columnFilters['key'])) {
            $where[]      = '`setting_key` LIKE :key';
            $params['key'] = '%' . $columnFilters['key'] . '%';
        }

        if (isset($columnFilters['admin_note'])) {
            $where[]           = '`admin_note` LIKE :admin_note';
            $params['admin_note'] = '%' . $columnFilters['admin_note'] . '%';
        }

        if (isset($columnFilters['is_admin_editable'])) {
            $where[]                   = '`is_admin_editable` = :is_admin_editable';
            $params['is_admin_editable'] = (int) $columnFilters['is_admin_editable'];
        }

        if (isset($columnFilters['value_type'])) {
            $where[]               = '`value_type` = :value_type';
            $params['value_type'] = $columnFilters['value_type'];
        }

        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmtFiltered = $this->pdo->prepare("SELECT COUNT(*) FROM `maa_settings_settings` {$whereSql}");
        $stmtFiltered->execute($params);
        $filtered = (int) $stmtFiltered->fetchColumn();

        $offset = ($page - 1) * $perPage;
        $stmt   = $this->pdo->prepare(
            "SELECT * FROM `maa_settings_settings` {$whereSql} ORDER BY `id` ASC LIMIT :limit OFFSET :offset",
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $items = $this->hydrateListItems($rows);

        return [
            'data'       => $items,
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'filtered' => $filtered,
            ],
        ];
    }

    /**
     * Returns every setting as a `setting_key => setting_value` map in storage order (unspecified
     * beyond that); rows whose key or value does not come back as a string are skipped.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException when the statement cannot be run and the connection does not throw (silent error mode)
     */
    public function listAsKeyValue(): array
    {
        $stmt = $this->pdo->query('SELECT `setting_key`, `setting_value` FROM `maa_settings_settings`');
        if ($stmt === false) {
            throw new \RuntimeException('Failed to fetch settings');
        }

        $result = [];
        /** @var array<string, mixed> $row */
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key   = $row['setting_key'] ?? null;
            $value = $row['setting_value'] ?? null;
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $row */
    private function hydrateDetail(array $row): SettingDTO
    {
        $id               = $row['id'] ?? null;
        $settingKey       = $row['setting_key'] ?? null;
        $settingValue     = $row['setting_value'] ?? null;
        $valueType        = $row['value_type'] ?? null;
        $isAdminEditable  = $row['is_admin_editable'] ?? null;
        $adminNote        = $row['admin_note'] ?? null;
        $createdAt        = $row['created_at'] ?? null;
        $updatedAt        = $row['updated_at'] ?? null;

        return new SettingDTO(
            id: (is_int($id) || is_string($id)) ? (int) $id : 0,
            settingKey: is_string($settingKey) ? $settingKey : '',
            settingValue: is_string($settingValue) ? $settingValue : '',
            valueType: is_string($valueType) ? $valueType : '',
            isAdminEditable: (is_int($isAdminEditable) || is_string($isAdminEditable)) && (int) $isAdminEditable === 1,
            adminNote: is_string($adminNote) ? $adminNote : null,
            createdAt: is_string($createdAt) ? $createdAt : '',
            updatedAt: is_string($updatedAt) ? $updatedAt : '',
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<SettingListItemDTO>
     */
    private function hydrateListItems(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->hydrateListItem($row);
        }
        return $items;
    }

    /** @param array<string, mixed> $row */
    private function hydrateListItem(array $row): SettingListItemDTO
    {
        $id               = $row['id'] ?? null;
        $settingKey       = $row['setting_key'] ?? null;
        $settingValue     = $row['setting_value'] ?? null;
        $valueType        = $row['value_type'] ?? null;
        $isAdminEditable  = $row['is_admin_editable'] ?? null;
        $adminNote        = $row['admin_note'] ?? null;
        $updatedAt        = $row['updated_at'] ?? null;

        return new SettingListItemDTO(
            id: (is_int($id) || is_string($id)) ? (int) $id : 0,
            settingKey: is_string($settingKey) ? $settingKey : '',
            settingValue: is_string($settingValue) ? $settingValue : '',
            valueType: is_string($valueType) ? $valueType : '',
            isAdminEditable: (is_int($isAdminEditable) || is_string($isAdminEditable)) && (int) $isAdminEditable === 1,
            adminNote: is_string($adminNote) ? $adminNote : null,
            updatedAt: is_string($updatedAt) ? $updatedAt : '',
        );
    }
}

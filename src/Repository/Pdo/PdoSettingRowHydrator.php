<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository\Pdo;

use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\DTO\SettingListItemDTO;
use Maatify\Settings\Exception\SettingsStorageException;

/**
 * Fail-closed row hydrator for the `maa_settings_settings` schema.
 *
 * @internal
 */
final readonly class PdoSettingRowHydrator
{
    private const MAX_UINT32 = 4294967295;
    private const MAX_UINT32_STRING = '4294967295';

    /**
     * Hydrates a full detail row into {@see SettingDTO} fail-closed.
     *
     * Requires all eight schema columns (`id`, `setting_key`, `setting_value`, `value_type`,
     * `is_admin_editable`, `admin_note`, `created_at`, `updated_at`) to be present with exact
     * supported representations: `id` as an `INT UNSIGNED` (`0..4294967295`) integer or pure
     * decimal string, `is_admin_editable` as exact `0`/`1`/`'0'`/`'1'`, `admin_note` as a present
     * `string|null`, and all other columns as exact strings (timestamps are preserved as stored
     * without parsing or normalizing). No unproved casting or default fabrication is performed.
     *
     * @param array<mixed, mixed> $row
     *
     * @throws SettingsStorageException when any required column is missing or has an invalid representation
     */
    public function hydrateDetail(array $row): SettingDTO
    {
        return new SettingDTO(
            id: $this->requireUnsignedInt32($row, 'id'),
            settingKey: $this->requireString($row, 'setting_key'),
            settingValue: $this->requireString($row, 'setting_value'),
            valueType: $this->requireString($row, 'value_type'),
            isAdminEditable: $this->requireTinyIntBool($row, 'is_admin_editable'),
            adminNote: $this->requireNullableString($row, 'admin_note'),
            createdAt: $this->requireString($row, 'created_at'),
            updatedAt: $this->requireString($row, 'updated_at'),
        );
    }

    /**
     * Hydrates a list-item row into {@see SettingListItemDTO} fail-closed.
     *
     * Requires the seven list columns (`id`, `setting_key`, `setting_value`, `value_type`,
     * `is_admin_editable`, `admin_note`, `updated_at`) with the same strict representation rules
     * as {@see self::hydrateDetail()}; `created_at` is not inspected.
     *
     * @param array<mixed, mixed> $row
     *
     * @throws SettingsStorageException when any required column is missing or has an invalid representation
     */
    public function hydrateListItem(array $row): SettingListItemDTO
    {
        return new SettingListItemDTO(
            id: $this->requireUnsignedInt32($row, 'id'),
            settingKey: $this->requireString($row, 'setting_key'),
            settingValue: $this->requireString($row, 'setting_value'),
            valueType: $this->requireString($row, 'value_type'),
            isAdminEditable: $this->requireTinyIntBool($row, 'is_admin_editable'),
            adminNote: $this->requireNullableString($row, 'admin_note'),
            updatedAt: $this->requireString($row, 'updated_at'),
        );
    }

    /**
     * Hydrates a key-value map row into a `[setting_key, setting_value]` tuple fail-closed.
     *
     * Validates only `setting_key` and `setting_value` as present exact strings; unread columns
     * from the settings table are not inspected.
     *
     * @param array<mixed, mixed> $row
     * @return array{0: string, 1: string}
     *
     * @throws SettingsStorageException when `setting_key` or `setting_value` is missing or not a string
     */
    public function hydrateKeyValueEntry(array $row): array
    {
        return [
            $this->requireString($row, 'setting_key'),
            $this->requireString($row, 'setting_value'),
        ];
    }

    /**
     * Requires `$column` to exist and represent an `INT UNSIGNED` value in `0..4294967295`.
     *
     * Accepts an `int` in range or a pure ASCII digit string (`/[0-9]+/`) whose unsigned decimal
     * value fits in 32 bits (rejecting signs, whitespace, floats, non-digits, and overflow without
     * coercing).
     *
     * @param array<mixed, mixed> $row
     *
     * @throws SettingsStorageException when missing, non-decimal, or out of `INT UNSIGNED` range
     */
    private function requireUnsignedInt32(array $row, string $column): int
    {
        if (! array_key_exists($column, $row)) {
            throw SettingsStorageException::malformedRow($column, 'is missing');
        }

        $value = $row[$column];
        if (is_int($value)) {
            if ($value < 0 || $value > self::MAX_UINT32) {
                throw SettingsStorageException::malformedRow($column, 'is out of INT UNSIGNED range');
            }

            return $value;
        }

        if (is_string($value)) {
            if (preg_match('/\A[0-9]+\z/', $value) !== 1) {
                throw SettingsStorageException::malformedRow($column, 'must be a decimal INT UNSIGNED representation');
            }

            $normalized = ltrim($value, '0');
            if ($normalized === '') {
                return 0;
            }

            if (strlen($normalized) > 10 || (strlen($normalized) === 10 && strcmp($normalized, self::MAX_UINT32_STRING) > 0)) {
                throw SettingsStorageException::malformedRow($column, 'is out of INT UNSIGNED range');
            }

            return (int) $normalized;
        }

        throw SettingsStorageException::malformedRow($column, 'must be an INT UNSIGNED integer or decimal string');
    }

    /**
     * Requires `$column` to exist and hold an exact `string` (no scalar-to-string coercion).
     *
     * @param array<mixed, mixed> $row
     *
     * @throws SettingsStorageException when missing or not a string
     */
    private function requireString(array $row, string $column): string
    {
        if (! array_key_exists($column, $row)) {
            throw SettingsStorageException::malformedRow($column, 'is missing');
        }

        if (! is_string($row[$column])) {
            throw SettingsStorageException::malformedRow($column, 'must be a string');
        }

        return $row[$column];
    }

    /**
     * Requires `$column` to be present in `$row` (`array_key_exists`) and hold either `string` or
     * `null`; an omitted key is rejected rather than treated as `null`.
     *
     * @param array<mixed, mixed> $row
     *
     * @throws SettingsStorageException when the key is missing or holds a non-string non-null value
     */
    private function requireNullableString(array $row, string $column): ?string
    {
        if (! array_key_exists($column, $row)) {
            throw SettingsStorageException::malformedRow($column, 'is missing');
        }

        if ($row[$column] !== null && ! is_string($row[$column])) {
            throw SettingsStorageException::malformedRow($column, 'must be a string or null');
        }

        return $row[$column];
    }

    /**
     * Requires `$column` to exist and hold an exact `TINYINT(1)` boolean flag: `0`, `1`, `'0'`, or
     * `'1'` (no truthy/falsy coercion or normalization).
     *
     * @param array<mixed, mixed> $row
     *
     * @throws SettingsStorageException when missing or outside `{0, 1, '0', '1'}`
     */
    private function requireTinyIntBool(array $row, string $column): bool
    {
        if (! array_key_exists($column, $row)) {
            throw SettingsStorageException::malformedRow($column, 'is missing');
        }

        $value = $row[$column];
        if ($value === 1 || $value === '1') {
            return true;
        }

        if ($value === 0 || $value === '0') {
            return false;
        }

        throw SettingsStorageException::malformedRow($column, 'must be 0 or 1');
    }
}

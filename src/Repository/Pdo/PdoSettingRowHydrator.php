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

    /** @param array<mixed, mixed> $row */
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

    /** @param array<mixed, mixed> $row */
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
     * @param array<mixed, mixed> $row
     * @return array{0: string, 1: string}
     */
    public function hydrateKeyValueEntry(array $row): array
    {
        return [
            $this->requireString($row, 'setting_key'),
            $this->requireString($row, 'setting_value'),
        ];
    }

    /** @param array<mixed, mixed> $row */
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

    /** @param array<mixed, mixed> $row */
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

    /** @param array<mixed, mixed> $row */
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

    /** @param array<mixed, mixed> $row */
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

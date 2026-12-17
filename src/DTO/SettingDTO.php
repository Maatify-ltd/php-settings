<?php

declare(strict_types=1);

namespace Maatify\Settings\DTO;

/**
 * Immutable detail view of one stored setting, as returned by key lookups.
 *
 * Carries every column of the settings table. Timestamps are the database `DATETIME` strings
 * (`Y-m-d H:i:s`) exactly as stored; no timezone conversion is applied. {@see self::jsonSerialize()}
 * uses the snake_case column names as keys.
 */
final readonly class SettingDTO implements \JsonSerializable
{
    /**
     * @param int         $id              internal row identity
     * @param string      $settingKey      stable business identifier, unique across settings
     * @param string      $settingValue    current value, always stored and returned as a string
     * @param string      $valueType       declared type identifier (for example `bool`, `int`, `string`, `date`, `datetime`, or a custom type known to the configured type provider)
     * @param bool        $isAdminEditable whether the value may be changed through the management service
     * @param string|null $adminNote       internal documentation of the setting, or null when none was written
     * @param string      $createdAt       creation time as stored
     * @param string      $updatedAt       last modification time as stored
     */
    public function __construct(
        public int $id,
        public string $settingKey,
        public string $settingValue,
        public string $valueType,
        public bool $isAdminEditable,
        public ?string $adminNote,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /**
     * Returns the setting as an array keyed by the snake_case column names, with `is_admin_editable` as a boolean.
     */
    public function jsonSerialize(): mixed
    {
        return [
            'id' => $this->id,
            'setting_key' => $this->settingKey,
            'setting_value' => $this->settingValue,
            'value_type' => $this->valueType,
            'is_admin_editable' => $this->isAdminEditable,
            'admin_note' => $this->adminNote,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}

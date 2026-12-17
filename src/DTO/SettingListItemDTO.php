<?php

declare(strict_types=1);

namespace Maatify\Settings\DTO;

/**
 * Immutable row of the paginated settings list.
 *
 * The same information as {@see SettingDTO} without `created_at`, because list screens only need
 * the modification time. Timestamps are the database `DATETIME` strings exactly as stored.
 */
final readonly class SettingListItemDTO implements \JsonSerializable
{
    /**
     * @param int         $id              internal row identity
     * @param string      $settingKey      stable business identifier, unique across settings
     * @param string      $settingValue    current value as a string
     * @param string      $valueType       declared type identifier
     * @param bool        $isAdminEditable whether the value may be changed through the management service
     * @param string|null $adminNote       internal documentation of the setting, or null when none was written
     * @param string      $updatedAt       last modification time as stored
     */
    public function __construct(
        public int $id,
        public string $settingKey,
        public string $settingValue,
        public string $valueType,
        public bool $isAdminEditable,
        public ?string $adminNote,
        public string $updatedAt,
    ) {}

    /**
     * Returns the row as an array keyed by the snake_case column names, with `is_admin_editable` as a boolean.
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
            'updated_at' => $this->updatedAt,
        ];
    }
}

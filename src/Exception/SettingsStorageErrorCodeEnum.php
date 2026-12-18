<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;

/**
 * Settings-owned error codes for {@see SettingsStorageException}.
 */
enum SettingsStorageErrorCodeEnum: string implements ErrorCodeInterface
{
    case PDO_ERROR_MODE_REQUIRED = 'SETTINGS_PDO_ERROR_MODE_REQUIRED';
    case READ_EXECUTION_FAILED = 'SETTINGS_STORAGE_READ_FAILED';
    case MALFORMED_ROW = 'SETTINGS_STORAGE_MALFORMED_ROW';
    case WRITE_EXECUTION_FAILED = 'SETTINGS_STORAGE_WRITE_FAILED';
    case STRICT_SQL_MODE_REQUIRED = 'SETTINGS_STRICT_SQL_MODE_REQUIRED';
    case SCHEMA_RESOLUTION_FAILED = 'SETTINGS_SCHEMA_RESOLUTION_FAILED';
    case REENTRANT_WRITE_REJECTED = 'SETTINGS_REENTRANT_WRITE_REJECTED';

    public function getValue(): string
    {
        return $this->value;
    }
}

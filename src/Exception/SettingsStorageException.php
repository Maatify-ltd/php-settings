<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Throwable;

/**
 * Raised when the settings repository detects a storage read prerequisite violation,
 * a non-throwing statement failure, or a malformed stored row during hydration.
 *
 * Extends {@see SystemMaatifyException} (HTTP 500, system category, unsafe for direct end-user
 * exposure) with settings-owned {@see SettingsStorageErrorCodeEnum} codes. Original driver
 * {@see \PDOException} instances and shared persistence exceptions propagate unchanged and are not
 * wrapped in this exception.
 */
final class SettingsStorageException extends SystemMaatifyException implements SettingsExceptionInterface
{
    private readonly ErrorCodeInterface $storageErrorCode;

    private function __construct(
        string $message,
        ErrorCodeInterface $storageErrorCode,
        ?Throwable $previous = null,
    ) {
        $this->storageErrorCode = $storageErrorCode;
        parent::__construct(message: $message, previous: $previous);
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return $this->storageErrorCode;
    }

    /**
     * The caller's PDO connection is not configured with `PDO::ERRMODE_EXCEPTION` or its error mode
     * cannot be verified.
     */
    public static function unsupportedPdoErrorMode(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "PDO connection must use PDO::ERRMODE_EXCEPTION ({$reason}).",
            SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED,
            $previous,
        );
    }

    /**
     * A direct PDO read statement failed without throwing an exception.
     */
    public static function statementFailed(string $operation, string $stage, ?Throwable $previous = null): self
    {
        return new self(
            "Settings storage read failed during [{$operation}] at [{$stage}].",
            SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED,
            $previous,
        );
    }

    /**
     * A stored row returned by the database does not satisfy the expected column or representation contract.
     */
    public static function malformedRow(string $column, string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "Malformed stored setting row: column [{$column}] {$reason}.",
            SettingsStorageErrorCodeEnum::MALFORMED_ROW,
            $previous,
        );
    }
}

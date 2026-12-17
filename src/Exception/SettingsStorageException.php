<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Throwable;

/**
 * Raised when a settings repository detects a storage prerequisite violation (such as missing
 * `PDO::ERRMODE_EXCEPTION` or non-strict SQL mode), a non-throwing statement failure, an invalid
 * schema resolution, a reentrant write, a write guard contradiction, or a malformed stored row
 * during hydration.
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

    /**
     * A settings write statement failed without throwing an exception or did not confirm SQLSTATE 00000 / cursor release.
     */
    public static function writeStatementFailed(string $operation, string $stage, ?Throwable $previous = null): self
    {
        return new self(
            "Settings storage write failed during [{$operation}] at [{$stage}].",
            SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED,
            $previous,
        );
    }

    /**
     * A guarded settings write observed a row count or locked-row state that contradicts the write guard.
     */
    public static function writeGuardContradiction(string $operation, string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "Settings storage write guard contradiction during [{$operation}]: {$reason}.",
            SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED,
            $previous,
        );
    }

    /**
     * The database session is not running in strict SQL mode (`STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`).
     */
    public static function strictSqlModeRequired(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "Strict SQL mode (STRICT_TRANS_TABLES or STRICT_ALL_TABLES) is required for settings writes ({$reason}).",
            SettingsStorageErrorCodeEnum::STRICT_SQL_MODE_REQUIRED,
            $previous,
        );
    }

    /**
     * The current database schema could not be resolved to a valid identifier for matched mutation execution.
     */
    public static function schemaResolutionFailed(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "Unable to resolve a valid settings database schema ({$reason}).",
            SettingsStorageErrorCodeEnum::SCHEMA_RESOLUTION_FAILED,
            $previous,
        );
    }

    /**
     * A settings write was invoked reentrantly on a repository instance while another write is already in progress.
     */
    public static function reentrantWrite(string $operation): self
    {
        return new self(
            "Reentrant settings write rejected during [{$operation}] while another write is in progress.",
            SettingsStorageErrorCodeEnum::REENTRANT_WRITE_REJECTED,
        );
    }
}

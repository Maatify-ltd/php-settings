<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Exception;

use Maatify\Exceptions\Enum\ErrorCategoryEnum;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\Settings\Exception\SettingsExceptionInterface;
use Maatify\Settings\Exception\SettingsStorageErrorCodeEnum;
use Maatify\Settings\Exception\SettingsStorageException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SettingsStorageExceptionTest extends TestCase
{
    public function testUnsupportedPdoErrorModeUsesSettingsOwnedCodeAndSystemCategory(): void
    {
        $previous = new RuntimeException('driver detail');
        $exception = SettingsStorageException::unsupportedPdoErrorMode('got mode 0', $previous);

        self::assertInstanceOf(SystemMaatifyException::class, $exception);
        self::assertInstanceOf(SettingsExceptionInterface::class, $exception);
        self::assertSame(ErrorCategoryEnum::SYSTEM, $exception->getCategory());
        self::assertSame(500, $exception->getHttpStatus());
        self::assertFalse($exception->isSafe());
        self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $exception->getErrorCode());
        self::assertSame('SETTINGS_PDO_ERROR_MODE_REQUIRED', $exception->getErrorCode()->getValue());
        self::assertNotSame(ErrorCodeEnum::DATABASE_CONNECTION_FAILED->getValue(), $exception->getErrorCode()->getValue());
        self::assertSame($previous, $exception->getPrevious());
    }

    public function testStatementFailedUsesSettingsOwnedCode(): void
    {
        $exception = SettingsStorageException::statementFailed('findByKey', 'prepare');

        self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $exception->getErrorCode());
        self::assertSame('SETTINGS_STORAGE_READ_FAILED', $exception->getErrorCode()->getValue());
        self::assertStringContainsString('findByKey', $exception->getMessage());
        self::assertStringContainsString('prepare', $exception->getMessage());
        self::assertNull($exception->getPrevious());
    }

    public function testMalformedRowUsesSettingsOwnedCodeAndNeverDatabaseConnectionFailed(): void
    {
        $exception = SettingsStorageException::malformedRow('id', 'must be an unsigned 32-bit integer');

        self::assertSame(SettingsStorageErrorCodeEnum::MALFORMED_ROW, $exception->getErrorCode());
        self::assertSame('SETTINGS_STORAGE_MALFORMED_ROW', $exception->getErrorCode()->getValue());
        self::assertNotSame(ErrorCodeEnum::DATABASE_CONNECTION_FAILED->getValue(), $exception->getErrorCode()->getValue());
        self::assertStringContainsString('id', $exception->getMessage());
    }

    public function testWriteStatementFailedUsesWriteSpecificCode(): void
    {
        $exception = SettingsStorageException::writeStatementFailed('updateValueGuarded', 'lockRead:prepare');

        self::assertInstanceOf(SystemMaatifyException::class, $exception);
        self::assertInstanceOf(SettingsExceptionInterface::class, $exception);
        self::assertSame(500, $exception->getHttpStatus());
        self::assertFalse($exception->isSafe());
        self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $exception->getErrorCode());
        self::assertSame('SETTINGS_STORAGE_WRITE_FAILED', $exception->getErrorCode()->getValue());
        self::assertNotSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $exception->getErrorCode());
        self::assertStringContainsString('updateValueGuarded', $exception->getMessage());
        self::assertStringContainsString('lockRead:prepare', $exception->getMessage());
    }

    public function testWriteGuardContradictionUsesWriteSpecificCode(): void
    {
        $exception = SettingsStorageException::writeGuardContradiction('updateValueGuarded', 'unexpected row count');

        self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $exception->getErrorCode());
        self::assertSame('SETTINGS_STORAGE_WRITE_FAILED', $exception->getErrorCode()->getValue());
        self::assertStringContainsString('unexpected row count', $exception->getMessage());
    }

    public function testStrictSqlModeRequiredUsesSettingsOwnedCode(): void
    {
        $exception = SettingsStorageException::strictSqlModeRequired('session is not in strict SQL mode');

        self::assertSame(SettingsStorageErrorCodeEnum::STRICT_SQL_MODE_REQUIRED, $exception->getErrorCode());
        self::assertSame('SETTINGS_STRICT_SQL_MODE_REQUIRED', $exception->getErrorCode()->getValue());
        self::assertStringContainsString('STRICT_TRANS_TABLES', $exception->getMessage());
    }

    public function testSchemaResolutionFailedUsesSettingsOwnedCode(): void
    {
        $exception = SettingsStorageException::schemaResolutionFailed('no active database selected');

        self::assertSame(SettingsStorageErrorCodeEnum::SCHEMA_RESOLUTION_FAILED, $exception->getErrorCode());
        self::assertSame('SETTINGS_SCHEMA_RESOLUTION_FAILED', $exception->getErrorCode()->getValue());
        self::assertStringContainsString('no active database selected', $exception->getMessage());
    }

    public function testReentrantWriteUsesSettingsOwnedCode(): void
    {
        $exception = SettingsStorageException::reentrantWrite('updateValueGuarded');

        self::assertSame(SettingsStorageErrorCodeEnum::REENTRANT_WRITE_REJECTED, $exception->getErrorCode());
        self::assertSame('SETTINGS_REENTRANT_WRITE_REJECTED', $exception->getErrorCode()->getValue());
        self::assertStringContainsString('updateValueGuarded', $exception->getMessage());
    }
}

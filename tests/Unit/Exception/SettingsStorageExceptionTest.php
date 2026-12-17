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
}

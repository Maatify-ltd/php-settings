<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Exception;

use Maatify\Exceptions\Contracts\ApiAwareExceptionInterface;
use Maatify\Exceptions\Exception\MaatifyException;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsExceptionInterface;
use PHPUnit\Framework\TestCase;

final class SettingsInvalidArgumentExceptionTest extends TestCase
{
    public function testEmptyField(): void
    {
        $exception = SettingsInvalidArgumentException::emptyField('settingKey');

        self::assertInstanceOf(SettingsInvalidArgumentException::class, $exception);
        self::assertInstanceOf(SettingsExceptionInterface::class, $exception);
        self::assertSame('Field [settingKey] must not be empty.', $exception->getMessage());
    }

    public function testKeyNotEditable(): void
    {
        $exception = SettingsInvalidArgumentException::keyNotEditable('system_id');

        self::assertSame('Setting key [system_id] is not editable from admin UI.', $exception->getMessage());
    }

    public function testInvalidValueType(): void
    {
        $exception = SettingsInvalidArgumentException::invalidValueType('custom');

        self::assertSame('Invalid value type [custom]. Allowed: bool, int, string, date, datetime.', $exception->getMessage());
    }

    public function testUsesTheMaatifyExceptionHierarchyAsInvalidArgument(): void
    {
        $exception = SettingsInvalidArgumentException::emptyField('settingKey');

        self::assertInstanceOf(MaatifyException::class, $exception);
        self::assertInstanceOf(ApiAwareExceptionInterface::class, $exception);
        self::assertSame(400, $exception->getHttpStatus());
        self::assertTrue($exception->isSafe());
    }

    public function testInvalidPaginationFactories(): void
    {
        $page = SettingsInvalidArgumentException::invalidPaginationPage(0);
        $perPage = SettingsInvalidArgumentException::invalidPaginationPerPage(-3);

        self::assertInstanceOf(SettingsExceptionInterface::class, $page);
        self::assertSame('Pagination page must be at least 1, got [0].', $page->getMessage());
        self::assertSame(400, $page->getHttpStatus());

        self::assertInstanceOf(SettingsExceptionInterface::class, $perPage);
        self::assertSame('Pagination per-page size must be at least 1, got [-3].', $perPage->getMessage());
        self::assertSame(400, $perPage->getHttpStatus());
    }
}

<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Consumer\Service;

use Maatify\Settings\Repository\SettingQueryRepositoryInterface;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Consumer\Service\SettingValueService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SettingValueServiceTest extends TestCase
{
    /** @var SettingQueryRepositoryInterface&MockObject */
    private SettingQueryRepositoryInterface $queryRepo;
    private SettingValueService $service;

    protected function setUp(): void
    {
        $this->queryRepo = $this->createMock(SettingQueryRepositoryInterface::class);
        $this->service = new SettingValueService($this->queryRepo);
    }

    public function testGetValue(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);

        $result = $this->service->getValue('maintenance');

        self::assertSame('0', $result);
    }

    public function testGetValueNotFound(): void
    {
        $this->queryRepo->method('findByKey')->with('unknown')->willReturn(null);

        $this->expectException(SettingsNotFoundException::class);
        $this->expectExceptionMessage('Setting with key [unknown] not found.');

        $this->service->getValue('unknown');
    }

    public function testGetBoolTrue(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '1',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);

        $result = $this->service->getBool('maintenance');

        self::assertTrue($result);
    }

    public function testGetBoolFalse(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '0',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);

        $result = $this->service->getBool('maintenance');

        self::assertFalse($result);
    }

    public function testGetInt(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'page_size',
            settingValue: '42',
            valueType: 'int',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('page_size')->willReturn($dto);

        $result = $this->service->getInt('page_size');

        self::assertSame(42, $result);
    }

    public function testGetString(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'app_name',
            settingValue: 'MyApp',
            valueType: 'string',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('app_name')->willReturn($dto);

        $result = $this->service->getString('app_name');

        self::assertSame('MyApp', $result);
    }

    public function testGetOrDefaultFound(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'ttl',
            settingValue: '30',
            valueType: 'int',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('ttl')->willReturn($dto);

        $result = $this->service->getOrDefault('ttl', 'default_value');

        self::assertSame('30', $result);
    }

    public function testGetOrDefaultNotFound(): void
    {
        $this->queryRepo->method('findByKey')->with('unknown')->willReturn(null);

        $result = $this->service->getOrDefault('unknown', 'default_value');

        self::assertSame('default_value', $result);
    }

    public function testGetOrDefaultBoolFound(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'maintenance',
            settingValue: '1',
            valueType: 'bool',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('maintenance')->willReturn($dto);

        $result = $this->service->getOrDefaultBool('maintenance', false);

        self::assertTrue($result);
    }

    public function testGetOrDefaultBoolNotFound(): void
    {
        $this->queryRepo->method('findByKey')->with('unknown')->willReturn(null);

        $result = $this->service->getOrDefaultBool('unknown', true);

        self::assertTrue($result);
    }

    public function testGetOrDefaultIntFound(): void
    {
        $dto = new SettingDTO(
            id: 1,
            settingKey: 'ttl',
            settingValue: '15',
            valueType: 'int',
            isAdminEditable: true,
            adminNote: null,
            createdAt: '2026-05-11 10:00:00',
            updatedAt: '2026-05-11 10:00:00',
        );

        $this->queryRepo->method('findByKey')->with('ttl')->willReturn($dto);

        $result = $this->service->getOrDefaultInt('ttl', 30);

        self::assertSame(15, $result);
    }

    public function testGetOrDefaultIntNotFound(): void
    {
        $this->queryRepo->method('findByKey')->with('unknown')->willReturn(null);

        $result = $this->service->getOrDefaultInt('unknown', 30);

        self::assertSame(30, $result);
    }

    public function testBooleanIsTrueWhenTheIntegerCastOfTheStoredStringIsOne(): void
    {
        $service = $this->serviceWithValues([
            'one' => '1',
            'leading_zero' => '01',
            'decimal' => '1.5',
            'numeric_prefix' => '1abc',
            'zero' => '0',
            'two' => '2',
            'word' => 'true',
            'blank' => '',
        ]);

        foreach (['one', 'leading_zero', 'decimal', 'numeric_prefix'] as $key) {
            self::assertTrue($service->getBool($key), $key);
        }
        foreach (['zero', 'two', 'word', 'blank'] as $key) {
            self::assertFalse($service->getBool($key), $key);
        }
    }

    public function testIntegerIsAPlainCastOfTheStoredString(): void
    {
        $service = $this->serviceWithValues(['n' => '42', 'text' => 'abc', 'prefix' => '12abc', 'neg' => '-5']);

        self::assertSame(42, $service->getInt('n'));
        self::assertSame(0, $service->getInt('text'));
        self::assertSame(12, $service->getInt('prefix'));
        self::assertSame(-5, $service->getInt('neg'));
    }

    /** @param array<string, string> $values */
    private function serviceWithValues(array $values): SettingValueService
    {
        return \Maatify\Settings\Testing\InMemorySettingValueService::make($values);
    }
}

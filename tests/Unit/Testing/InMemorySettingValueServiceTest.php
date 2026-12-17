<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Testing;

use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Testing\InMemorySettingValueService;
use PHPUnit\Framework\TestCase;

final class InMemorySettingValueServiceTest extends TestCase
{
    public function testServesTheGivenRowsThroughTheProductionReadPath(): void
    {
        $service = InMemorySettingValueService::make(['maintenance' => '1', 'page_size' => '25', 'name' => 'Athar']);

        self::assertTrue($service->getBool('maintenance'));
        self::assertSame(25, $service->getInt('page_size'));
        self::assertSame('Athar', $service->getString('name'));
    }

    public function testAnAbsentKeyHasNoRow(): void
    {
        $service = InMemorySettingValueService::make();

        $this->expectException(SettingsNotFoundException::class);
        $service->getValue('missing');
    }

    public function testDefaultsApplyOnlyWhenTheRowIsAbsent(): void
    {
        $service = InMemorySettingValueService::make(['page_size' => '25']);

        self::assertSame(25, $service->getOrDefaultInt('page_size', 10));
        self::assertSame(10, $service->getOrDefaultInt('missing', 10));
    }
}

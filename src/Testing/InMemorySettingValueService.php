<?php

declare(strict_types=1);

namespace Maatify\Settings\Testing;

use Maatify\Settings\Consumer\Service\SettingValueService;

/**
 * Test double for consumers: the real {@see SettingValueService} over
 * in-memory rows, so consumer tests exercise the production read path
 * without a database.
 *
 * Intended for consumer test suites only; it is not a runtime component.
 */
final class InMemorySettingValueService
{
    /**
     * @param array<string, string> $settings setting_key => stored value; an absent key has no row.
     */
    public static function make(array $settings = []): SettingValueService
    {
        return new SettingValueService(new InMemorySettingQueryRepository($settings));
    }
}

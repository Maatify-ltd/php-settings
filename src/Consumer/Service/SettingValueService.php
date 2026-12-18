<?php

declare(strict_types=1);

namespace Maatify\Settings\Consumer\Service;

use Maatify\Settings\Repository\SettingQueryRepositoryInterface;
use Maatify\Settings\Exception\SettingsNotFoundException;

/**
 * Read-only runtime access to stored settings for application code.
 *
 * Every getter reads the current stored value through a {@see SettingQueryRepositoryInterface}
 * on each call (no caching) and converts the stored string. A missing key raises
 * {@see SettingsNotFoundException}; the `getOrDefault*` variants return the supplied default
 * instead. The service never writes and never validates stored values against their declared
 * type: conversion is a plain cast of whatever string is stored.
 */
final class SettingValueService
{
    /**
     * @param SettingQueryRepositoryInterface $queryRepo source of the stored settings
     */
    public function __construct(private readonly SettingQueryRepositoryInterface $queryRepo) {}

    /**
     * Returns the stored string value of a setting exactly as stored.
     *
     * How keys are matched (for example case sensitivity) is decided by the configured repository,
     * not by this service: the PDO repository follows the collation of the key column (case-insensitive
     * for the shipped schema), the in-memory test double compares keys exactly. Failures raised by
     * the configured query repository propagate unchanged without wrapping.
     *
     * @param string $settingKey the stable setting identifier
     *
     * @throws SettingsNotFoundException when no setting has that key
     */
    public function getValue(string $settingKey): string
    {
        $dto = $this->queryRepo->findByKey($settingKey);

        if ($dto === null) {
            throw SettingsNotFoundException::withKey($settingKey);
        }

        return $dto->settingValue;
    }

    /**
     * Returns the stored value as a boolean: true when PHP's `(int)` cast of the stored string is 1.
     *
     * The canonical stored forms are `'0'` and `'1'`. The cast is not strict: `'01'`, `'1.5'` and
     * `'1abc'` also give true, while `'true'`, `'2'` and the empty string give false. The declared
     * value type is not consulted. Failures raised by the configured query repository propagate
     * unchanged without wrapping.
     *
     * @throws SettingsNotFoundException when no setting has that key
     */
    public function getBool(string $settingKey): bool
    {
        $value = $this->getValue($settingKey);
        return (int) $value === 1;
    }

    /**
     * Returns the stored value cast to an integer.
     *
     * The cast is PHP's `(int)` on the stored string, so a non-numeric value becomes 0 and a numeric
     * prefix is honored; the declared value type is not consulted. Failures raised by the
     * configured query repository propagate unchanged without wrapping.
     *
     * @throws SettingsNotFoundException when no setting has that key
     */
    public function getInt(string $settingKey): int
    {
        $value = $this->getValue($settingKey);
        return (int) $value;
    }

    /**
     * Returns the stored value as a string; identical to {@see self::getValue()}.
     *
     * Failures raised by the configured query repository propagate unchanged without wrapping.
     *
     * @throws SettingsNotFoundException when no setting has that key
     */
    public function getString(string $settingKey): string
    {
        return $this->getValue($settingKey);
    }

    /**
     * Returns the stored string value, or `$default` when no setting has that key.
     *
     * Catches any {@see SettingsNotFoundException} reaching this call — whether raised by
     * {@see self::getValue()} when `findByKey()` returns `null` or thrown directly by a custom
     * repository — without inspecting its origin. Any other failure from the configured repository
     * propagates unchanged without wrapping; custom repositories are responsible for not
     * translating storage or driver failures into `null` or {@see SettingsNotFoundException}.
     */
    public function getOrDefault(string $settingKey, string $default): string
    {
        try {
            return $this->getValue($settingKey);
        } catch (SettingsNotFoundException) {
            return $default;
        }
    }

    /**
     * Returns the stored value as a boolean (see {@see self::getBool()}), or `$default` when no setting
     * has that key.
     *
     * Catches any {@see SettingsNotFoundException} (from `null` absence or thrown directly by a
     * custom repository); any other failure from the configured repository propagates unchanged
     * without wrapping, and custom repositories must not translate failures into `null` or
     * {@see SettingsNotFoundException}.
     */
    public function getOrDefaultBool(string $settingKey, bool $default): bool
    {
        try {
            return $this->getBool($settingKey);
        } catch (SettingsNotFoundException) {
            return $default;
        }
    }

    /**
     * Returns the stored value cast to an integer (see {@see self::getInt()}), or `$default` when no
     * setting has that key.
     *
     * Catches any {@see SettingsNotFoundException} (from `null` absence or thrown directly by a
     * custom repository); any other failure from the configured repository propagates unchanged
     * without wrapping, and custom repositories must not translate failures into `null` or
     * {@see SettingsNotFoundException}.
     */
    public function getOrDefaultInt(string $settingKey, int $default): int
    {
        try {
            return $this->getInt($settingKey);
        } catch (SettingsNotFoundException) {
            return $default;
        }
    }
}

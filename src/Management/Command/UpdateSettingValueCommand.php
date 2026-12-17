<?php

declare(strict_types=1);

namespace Maatify\Settings\Management\Command;

use Maatify\Settings\Exception\SettingsInvalidArgumentException;

/**
 * Request to change the stored value of one setting.
 *
 * The command only guarantees a non-blank key; whether the setting exists, is editable and accepts
 * the value is decided when the command is executed by the management service.
 */
final readonly class UpdateSettingValueCommand
{
    /**
     * @param string $settingKey   key of the setting to change; must not be empty or whitespace only
     * @param string $settingValue new value as a string; any string including the empty string is accepted here
     *
     * @throws SettingsInvalidArgumentException when the key is empty or whitespace only
     */
    public function __construct(
        public string $settingKey,
        public string $settingValue,
    ) {
        if (trim($settingKey) === '') {
            throw SettingsInvalidArgumentException::emptyField('settingKey');
        }
    }
}

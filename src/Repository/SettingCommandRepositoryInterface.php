<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository;

use Maatify\Settings\Management\Command\UpdateSettingValueCommand;

/**
 * Write side of the settings storage.
 *
 * Only the stored value of an existing setting can be changed; creating, deleting and re-typing
 * settings are not part of this contract.
 */
interface SettingCommandRepositoryInterface
{
    /**
     * Stores a new value for an existing setting.
     *
     * @return bool true when a setting with the command's key exists (even if the value was already
     *              identical and nothing changed), false when no such setting exists
     */
    public function updateValue(UpdateSettingValueCommand $command): bool;
}

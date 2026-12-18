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
     * Returns `true` only for a confirmed matched write success (including an identical-value
     * no-op where the row matched and no column changed), and `false` only for a confirmed missing
     * key. Any storage, connection, or driver failure must throw and preserve its throwable rather
     * than returning `false`.
     *
     * Transaction ownership, isolation, and durability semantics belong to the implementation
     * rather than being implied solely by row existence or `rowCount()`. For the official PDO
     * implementation, see {@see \Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository} and
     * its `lastSettlement()` receipt contract.
     *
     * @return bool true on confirmed matched write success (including no-op), false only on confirmed absence
     */
    public function updateValue(UpdateSettingValueCommand $command): bool;
}

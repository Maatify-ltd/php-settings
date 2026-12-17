<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository;

use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;

/**
 * Optional additive write capability for command repositories that lock the target setting row,
 * run caller validation against that locked state, and apply the value update within one atomic
 * transactional scope.
 *
 * Custom {@see SettingCommandRepositoryInterface} implementations are not required to implement
 * this interface. {@see \Maatify\Settings\Management\Service\SettingManagementService} dispatches
 * to this capability when available and keeps the legacy read-then-write delegation otherwise.
 *
 * The `$validate` callback must perform pure validation over the supplied {@see SettingDTO} only:
 * no SQL or I/O on the connection, no reentrant calls into the repository, no transaction control,
 * and no external side effects.
 */
interface GuardedSettingCommandRepositoryInterface extends SettingCommandRepositoryInterface
{
    /**
     * Locks the target setting row, invokes `$validate` with the locked {@see SettingDTO}, and
     * updates only `setting_value` when validation succeeds.
     *
     * When no setting has the command's key, `$validate` is not invoked and `false` is returned
     * after the atomic scope settles. When `$validate` throws, no update is issued and the
     * throwable propagates unchanged while the implementation attempts local rollback or savepoint
     * undo; callers using {@see \Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository} must
     * inspect `lastSettlement()` before any further SQL to confirm cleanup and connection state.
     *
     * @param callable(SettingDTO): void $validate pure validation callback executed against the locked row
     *
     * @return bool true when the setting existed, passed validation, and the update settled
     *              (including an identical-value no-op; pending when inside a caller-owned
     *              transaction); false only for a confirmed missing key
     */
    public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool;
}

<?php

declare(strict_types=1);

namespace Maatify\Settings\Management\Service;

use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\GuardedSettingCommandRepositoryInterface;
use Maatify\Settings\Repository\SettingCommandRepositoryInterface;
use Maatify\Settings\Repository\SettingQueryRepositoryInterface;

/**
 * Administrative operations over the stored settings: inspect, list and change values.
 *
 * Writes are guarded: a setting can only be changed when it exists, is flagged editable and the new
 * value satisfies the rules of its declared type, as decided by the configured
 * {@see SettingValueTypeProviderInterface}. When the command repository implements
 * {@see GuardedSettingCommandRepositoryInterface} (as the official
 * {@see \Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository} does), the service delegates
 * the locking read, validation callback, and guarded update as one atomic operation without relying
 * on a prior unlocked read from `$queryRepo`. Custom {@see SettingCommandRepositoryInterface}
 * implementations that do not implement the optional guarded capability keep the legacy
 * read-then-write delegation, and the caller is responsible for ensuring equivalent concurrency
 * isolation between query and command operations. The service performs no authorization and no
 * auditing; those belong to the calling application.
 */
final class SettingManagementService
{
    /**
     * @param SettingCommandRepositoryInterface  $commandRepo  persists value changes
     * @param SettingQueryRepositoryInterface    $queryRepo    reads settings
     * @param SettingValueTypeProviderInterface  $typeProvider validates values per type; defaults to the built-in types
     */
    public function __construct(
        private readonly SettingCommandRepositoryInterface $commandRepo,
        private readonly SettingQueryRepositoryInterface $queryRepo,
        private readonly SettingValueTypeProviderInterface $typeProvider = new DefaultSettingValueTypeProvider(),
    ) {}

    /**
     * Returns the full detail of one setting.
     *
     * @throws SettingsNotFoundException when no setting has that key
     */
    public function getByKey(string $settingKey): SettingDTO
    {
        $dto = $this->queryRepo->findByKey($settingKey);

        if ($dto === null) {
            throw SettingsNotFoundException::withKey($settingKey);
        }

        return $dto;
    }

    /**
     * Changes the stored value of a setting after validating the change.
     *
     * Checks run in order: the setting exists, it is editable, the value satisfies the declared type.
     * Nothing is written when a check fails. The stored declared type is never changed.
     *
     * A normal `void` return confirms the write settled: it does not by itself mean the change is
     * durable when running inside a caller-owned outer transaction (pending until outer commit), nor
     * that a row changed when the new value is identical to the stored value (no-op). When
     * `$commandRepo` is {@see \Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository}, inspect
     * `$commandRepo->lastSettlement()` after every return or throw before issuing further SQL.
     *
     * When `$commandRepo` implements {@see GuardedSettingCommandRepositoryInterface}, validation
     * runs against the locked row inside one atomic write scope (and `$queryRepo` is not consulted
     * for the write decision). Otherwise, the legacy `$queryRepo->findByKey()` then
     * `$commandRepo->updateValue()` sequence is preserved.
     *
     * @throws SettingsNotFoundException         when the key does not exist (including when a custom non-guarded repository sees the row disappear between check and write)
     * @throws SettingsInvalidArgumentException  when the setting is not editable, or the value violates the rules of its declared type (or the type is unknown to the provider)
     */
    public function updateValue(UpdateSettingValueCommand $command): void
    {
        if ($this->commandRepo instanceof GuardedSettingCommandRepositoryInterface) {
            $updated = $this->commandRepo->updateValueGuarded(
                $command,
                function (SettingDTO $setting) use ($command): void {
                    if (! $setting->isAdminEditable) {
                        throw SettingsInvalidArgumentException::keyNotEditable($command->settingKey);
                    }

                    $this->typeProvider->validate($command->settingValue, $setting->valueType);
                },
            );

            if (! $updated) {
                throw SettingsNotFoundException::withKey($command->settingKey);
            }

            return;
        }

        $setting = $this->getByKey($command->settingKey);

        if (! $setting->isAdminEditable) {
            throw SettingsInvalidArgumentException::keyNotEditable($command->settingKey);
        }

        $this->typeProvider->validate($command->settingValue, $setting->valueType);

        if (! $this->commandRepo->updateValue($command)) {
            throw SettingsNotFoundException::withKey($command->settingKey);
        }
    }

    /**
     * Returns one page of settings together with pagination counts.
     *
     * Delegates to the query repository; see {@see SettingQueryRepositoryInterface::list()} for the
     * meaning of the arguments, the supported filters and the shape of the result.
     *
     * @param  array<string, string|int>  $columnFilters
     * @return array{data: list<\Maatify\Settings\DTO\SettingListItemDTO>, pagination: array{page: int, per_page: int, total: int, filtered: int}}
     */
    public function list(int $page, int $perPage, ?string $globalSearch, array $columnFilters): array
    {
        return $this->queryRepo->list($page, $perPage, $globalSearch, $columnFilters);
    }

    /**
     * Returns every setting as a `setting_key => setting_value` map, in storage order.
     *
     * @return array<string, string>
     */
    public function listAsKeyValue(): array
    {
        return $this->queryRepo->listAsKeyValue();
    }
}

<?php

declare(strict_types=1);

namespace Maatify\Settings\Management\Service;

use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\SettingCommandRepositoryInterface;
use Maatify\Settings\Repository\SettingQueryRepositoryInterface;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Management\Service\SettingValueTypeProviderInterface;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Management\Service\DefaultSettingValueTypeProvider;

/**
 * Administrative operations over the stored settings: inspect, list and change values.
 *
 * Writes are guarded: a setting can only be changed when it exists, is flagged editable and the new
 * value satisfies the rules of its declared type, as decided by the configured
 * {@see SettingValueTypeProviderInterface}. The service performs no authorization, no auditing and
 * no transaction handling; those belong to the calling application.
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
     * @throws SettingsNotFoundException         when the key does not exist, including when the row disappears between the check and the write
     * @throws SettingsInvalidArgumentException  when the setting is not editable, or the value violates the rules of its declared type (or the type is unknown to the provider)
     */
    public function updateValue(UpdateSettingValueCommand $command): void
    {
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

<?php

declare(strict_types=1);

namespace Maatify\Settings\Testing;

use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\DTO\SettingListItemDTO;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Repository\SettingQueryRepositoryInterface;

/**
 * In-memory {@see SettingQueryRepositoryInterface} for consumer tests.
 *
 * Accepts string-keyed test data (`array<string, string>`) and is not a general runtime substitute
 * for {@see \Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository}. Supports global search on
 * the key and pagination; column filters are not supported and are rejected explicitly instead of
 * being silently ignored.
 */
final class InMemorySettingQueryRepository implements SettingQueryRepositoryInterface
{
    /**
     * @param array<string, string> $settings setting_key => stored value; every key is reported as an editable `int` setting with identity 1 by {@see self::findByKey()}
     */
    public function __construct(private readonly array $settings) {}

    /**
     * Finds a setting by exact (case-sensitive) key.
     *
     * The returned DTO always has identity 1, type `int`, editable true and empty timestamps: only
     * the key and the value are meaningful in this test double.
     */
    public function findByKey(string $settingKey): ?SettingDTO
    {
        return isset($this->settings[$settingKey])
            ? new SettingDTO(1, $settingKey, $this->settings[$settingKey], 'int', true, null, '', '')
            : null;
    }

    /**
     * Returns one page of the given settings in insertion order, optionally narrowed by a substring
     * of the key.
     *
     * Identities are assigned 1..n in insertion order. `total` is every setting, `filtered` those
     * matching the search. Null and the empty string apply no search; any other text, including a
     * whitespace-only string, is compared exactly as given (no trimming), unlike the PDO repository.
     * Column filters are not supported.
     *
     * @throws SettingsInvalidArgumentException when `$page < 1` or `$perPage < 1`
     * @throws \LogicException                  when any column filter is given
     */
    public function list(int $page, int $perPage, ?string $globalSearch, array $columnFilters): array
    {
        if ($page < 1) {
            throw SettingsInvalidArgumentException::invalidPaginationPage($page);
        }

        if ($perPage < 1) {
            throw SettingsInvalidArgumentException::invalidPaginationPerPage($perPage);
        }

        if ($columnFilters !== []) {
            throw new \LogicException('InMemorySettingQueryRepository does not support column filters.');
        }

        $items = [];
        $id = 0;
        foreach ($this->settings as $key => $value) {
            ++$id;
            if ($globalSearch === null || $globalSearch === '' || str_contains($key, $globalSearch)) {
                $items[] = new SettingListItemDTO($id, $key, $value, 'int', true, null, '');
            }
        }

        return [
            'data' => array_slice($items, max(0, ($page - 1) * $perPage), $perPage),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => count($this->settings),
                'filtered' => count($items),
            ],
        ];
    }

    /**
     * Returns the given string-keyed test settings unchanged.
     *
     * Because this test double accepts `array<string, string>` input, PHP array key semantics apply
     * to the supplied array as constructed by the caller; keys outside the declared input contract
     * are not promised.
     *
     * @return array<int|string, string>
     */
    public function listAsKeyValue(): array
    {
        return $this->settings;
    }
}

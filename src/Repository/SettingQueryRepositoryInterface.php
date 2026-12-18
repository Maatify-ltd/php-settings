<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository;

use Maatify\Settings\DTO\SettingDTO;

/**
 * Read side of the settings storage.
 */
interface SettingQueryRepositoryInterface
{
    /**
     * Finds one setting by its key.
     *
     * @return SettingDTO|null the setting, or null when no setting has that key
     */
    public function findByKey(string $settingKey): ?SettingDTO;

    /**
     * Returns one page of settings, ordered by identity ascending, with pagination counts.
     *
     * @param int                         $page          one-based page number; must be at least 1
     * @param int                         $perPage       page size; must be at least 1
     * @param string|null                 $globalSearch  text matched as a substring: the PDO repository matches it anywhere in the key or the administrator note, the in-memory test double in the key only (it holds no administrator notes); null or the empty string applies no search, while the handling of a whitespace-only string is repository-dependent (the PDO repository trims the text and so applies no search for whitespace only; the in-memory test double compares the text as given, so whitespace-only matches no key)
     * @param array<string, string|int>   $columnFilters filters combined with AND; which keys are supported is repository-dependent (the PDO repository recognizes `id`, `key`, `admin_note`, `is_admin_editable` and `value_type` and ignores other keys), and an implementation may reject filters it does not support by throwing a `\LogicException`, as the in-memory test double does for every filter
     * @return array{data: list<\Maatify\Settings\DTO\SettingListItemDTO>, pagination: array{page: int, per_page: int, total: int, filtered: int}}
     *
     * @throws \Maatify\Settings\Exception\SettingsInvalidArgumentException when `$page < 1` or `$perPage < 1`
     */
    public function list(int $page, int $perPage, ?string $globalSearch, array $columnFilters): array;

    /**
     * Returns every setting as a `setting_key => setting_value` map.
     *
     * Because the map is a native PHP array, canonical integer string keys (such as `'1'`) become
     * `int` array keys under PHP array semantics, while non-canonical numeric strings (such as
     * `'01'`) remain `string` keys. Entry order is not guaranteed unless an implementation states
     * otherwise (the PDO implementation executes without an `ORDER BY` clause).
     *
     * @return array<int|string, string>
     */
    public function listAsKeyValue(): array;
}

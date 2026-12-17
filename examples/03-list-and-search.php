<?php

declare(strict_types=1);

// Example 03 — list, search and filter settings for an administration screen.
//
// Prerequisite: `schema/settings.sql` is installed in the database named by SETTINGS_EXAMPLE_DSN.
// This example requires an empty settings table: it writes the four `example_*` rows it lists, and a
// `LIKE` search treats `_` as "any single character", so a foreign key such as `exampleXother` would
// also match `example_`. It refuses to run, and writes nothing, when the table already holds rows.

require __DIR__ . '/../vendor/autoload.php';

use Maatify\Settings\DTO\SettingCollectionDTO;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;

$pdo = new PDO(
    (string) getenv('SETTINGS_EXAMPLE_DSN'),
    (string) getenv('SETTINGS_EXAMPLE_USER'),
    (string) getenv('SETTINGS_EXAMPLE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$existing = $pdo->query('SELECT COUNT(*) FROM `maa_settings_settings`');
if ($existing === false || (int) $existing->fetchColumn() !== 0) {
    fwrite(STDERR, 'Example 03 requires an empty settings table; use a fresh development database.' . PHP_EOL);
    exit(1);
}

$pdo->exec(
    "INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`) VALUES
        ('example_maintenance', '0', 'bool', 1, 'Maintenance mode'),
        ('example_page_size', '20', 'int', 1, 'Rows per page'),
        ('example_retention_days', '30', 'int', 1, 'How long rows are kept'),
        ('example_site_name', 'Example', 'string', 0, 'Public site name')",
);

$admin = new SettingManagementService(new PdoSettingCommandRepository($pdo), new PdoSettingQueryRepository($pdo));

// Input -> Public Call -> Result: one page, ordered by identity, with counts.
// On the empty table above, the global search "example_" matches only this example's rows.
$page = $admin->list(1, 2, 'example_', []);
echo 'page 1: ' . implode(', ', array_map(static fn($item): string => $item->settingKey, $page['data'])) . PHP_EOL;
echo 'filtered ' . $page['pagination']['filtered'] . ' of ' . $page['pagination']['total'] . ' settings' . PHP_EOL;

// Global search matches the key or the administrator note; a filter narrows by column.
$search = $admin->list(1, 10, 'kept', []);
echo 'search "kept": ' . $search['data'][0]->settingKey . PHP_EOL;
$integers = $admin->list(1, 10, 'example_', ['value_type' => 'int']);
echo 'integers: ' . $integers['pagination']['filtered'] . PHP_EOL;

// A DTO collection is iterable and JSON-serializable for an API response.
$collection = new SettingCollectionDTO($page['data']);
echo json_encode($collection, JSON_THROW_ON_ERROR) . PHP_EOL;

// Whole-table key/value map, for example to warm a cache.
$map = $admin->listAsKeyValue();
echo 'the map holds ' . (isset($map['example_page_size']) ? 'example_page_size = ' . $map['example_page_size'] : 'no page size') . PHP_EOL;

if ($page['pagination']['filtered'] !== 4 || count($page['data']) !== 2 || $search['data'][0]->settingKey !== 'example_retention_days' || $integers['pagination']['filtered'] !== 2 || ($map['example_page_size'] ?? null) !== '20') {
    fwrite(STDERR, 'Example 03 did not produce the documented results.' . PHP_EOL);
    exit(1);
}

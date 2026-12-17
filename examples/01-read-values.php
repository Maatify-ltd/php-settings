<?php

declare(strict_types=1);

// Example 01 — read settings through the Consumer API.
//
// Prerequisite: `schema/settings.sql` is installed in the database named by SETTINGS_EXAMPLE_DSN.
// This example requires an empty settings table: it inserts its own sample rows and refuses to run,
// writing nothing, when the table already holds rows, so existing settings are never replaced.
//
//   SETTINGS_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=app' SETTINGS_EXAMPLE_USER=app \
//   SETTINGS_EXAMPLE_PASSWORD=secret php examples/01-read-values.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\Settings\Consumer\Service\SettingValueService;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;

$pdo = new PDO(
    (string) getenv('SETTINGS_EXAMPLE_DSN'),
    (string) getenv('SETTINGS_EXAMPLE_USER'),
    (string) getenv('SETTINGS_EXAMPLE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$existing = $pdo->query('SELECT COUNT(*) FROM `maa_settings_settings`');
if ($existing === false || (int) $existing->fetchColumn() !== 0) {
    fwrite(STDERR, 'Example 01 requires an empty settings table; use a fresh development database.' . PHP_EOL);
    exit(1);
}

// The consuming application owns its keys: it inserts its own rows.
$pdo->exec(
    "INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`) VALUES
        ('maintenance', '0', 'bool', 1, 'Maintenance mode'),
        ('page_size', '20', 'int', 1, 'Rows per page'),
        ('site_name', 'Example', 'string', 1, NULL)",
);

$values = new SettingValueService(new PdoSettingQueryRepository($pdo));

// Input -> Public Call -> Result
echo 'maintenance: ' . var_export($values->getBool('maintenance'), true) . PHP_EOL;     // false
echo 'page_size: ' . $values->getInt('page_size') . PHP_EOL;                            // 20
echo 'site_name: ' . $values->getString('site_name') . PHP_EOL;                         // Example

// Boundary: a missing key raises SettingsNotFoundException, or falls back with getOrDefault*().
try {
    $values->getValue('missing');
    exit(1);
} catch (SettingsNotFoundException $exception) {
    echo 'missing: ' . $exception->getMessage() . PHP_EOL;
}
echo 'fallback: ' . $values->getOrDefaultInt('missing', 7) . PHP_EOL;                  // 7

if ($values->getBool('maintenance') !== false || $values->getInt('page_size') !== 20 || $values->getOrDefaultInt('missing', 7) !== 7) {
    fwrite(STDERR, 'Example 01 did not produce the documented results.' . PHP_EOL);
    exit(1);
}

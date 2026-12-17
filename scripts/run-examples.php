<?php

declare(strict_types=1);

// Smoke execution of every root example on the disposable database provisioned by
// scripts/with-integration-db.sh (composer verify:examples). Each database example starts from
// a freshly installed `schema/settings.sql`; the table is removed afterwards.

require __DIR__ . '/../vendor/autoload.php';

use Maatify\Settings\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Settings\Tests\Support\ProcessRunner;

$root = dirname(__DIR__);
$pdo = IntegrationDatabase::connect();
$schema = file_get_contents($root . '/schema/settings.sql');
if ($schema === false) {
    fwrite(STDERR, 'Cannot read schema/settings.sql' . PHP_EOL);
    exit(1);
}

$examples = glob($root . '/examples/[0-9][0-9]-*.php');
if ($examples === false || $examples === []) {
    fwrite(STDERR, 'No examples found.' . PHP_EOL);
    exit(1);
}
sort($examples);

$environment = [
    'PATH' => (string) getenv('PATH'),
    'HOME' => (string) getenv('HOME'),
    'SETTINGS_EXAMPLE_DSN' => (string) getenv('SETTINGS_INTEGRATION_DB_DSN'),
    'SETTINGS_EXAMPLE_USER' => (string) getenv('SETTINGS_INTEGRATION_DB_USER'),
    'SETTINGS_EXAMPLE_PASSWORD' => (string) getenv('SETTINGS_INTEGRATION_DB_PASSWORD'),
];

$failed = false;
foreach ($examples as $example) {
    $pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
    $pdo->exec($schema);

    $result = ProcessRunner::run([PHP_BINARY, $example], $root, $environment);
    $name = basename($example);
    if ($result['status'] !== 0) {
        $failed = true;
        fwrite(STDERR, 'FAILED ' . $name . ' (exit ' . $result['status'] . ')' . PHP_EOL . $result['stdout'] . $result['stderr']);
        continue;
    }
    echo 'ok     ' . $name . PHP_EOL;
}

$pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');

if ($failed) {
    exit(1);
}
echo 'Every example ran to completion (' . count($examples) . ').' . PHP_EOL;

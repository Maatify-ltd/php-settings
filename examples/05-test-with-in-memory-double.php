<?php

declare(strict_types=1);

// Example 05 — test application code against the shipped in-memory double.
//
// No database is needed. `InMemorySettingValueService::make()` returns the real
// `SettingValueService` over in-memory rows, so a consumer's tests exercise the production
// read path. It is a test aid, not a runtime component.

require __DIR__ . '/../vendor/autoload.php';

use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Testing\InMemorySettingValueService;

// Input -> Public Call -> Result
$values = InMemorySettingValueService::make(['maintenance' => '1', 'page_size' => '25']);

echo 'maintenance: ' . var_export($values->getBool('maintenance'), true) . PHP_EOL; // true
echo 'page_size: ' . $values->getInt('page_size') . PHP_EOL;                        // 25

// Boundary: an absent key has no row; keys are compared exactly (case-sensitive).
$missing = false;
try {
    $values->getValue('Maintenance');
} catch (SettingsNotFoundException) {
    $missing = true;
}

if ($values->getBool('maintenance') !== true || $values->getInt('page_size') !== 25 || $missing !== true) {
    fwrite(STDERR, 'Example 05 did not produce the documented results.' . PHP_EOL);
    exit(1);
}

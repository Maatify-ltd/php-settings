<?php

declare(strict_types=1);

// Deterministic constraint-boundary verification of composer.json `require.php`
// (CI_WORKFLOW_STANDARD 7.1). Uses Composer's own constraint semantics and only
// simulates versions: no interpreter below a floor is run or installed.

use Composer\Semver\Semver;

require __DIR__ . '/../vendor/autoload.php';

$composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
$constraint = is_array($composer) && is_array($composer['require'] ?? null) && is_string($composer['require']['php'] ?? null)
    ? $composer['require']['php']
    : null;
if ($constraint === null) {
    fwrite(STDERR, 'composer.json has no require.php constraint' . PHP_EOL);
    exit(1);
}

// Floors owned by COMPOSER_PACKAGE_STANDARD 15.1.1 (minor => first accepted patch).
$floors = ['8.4' => 27, '8.5' => 12];

$cases = [];
foreach ($floors as $minor => $patch) {
    $cases[] = [$minor . '.' . $patch, true, 'floor of ' . $minor];
    $cases[] = [$minor . '.' . ($patch - 1), false, 'patch below the floor of ' . $minor];
}
$cases[] = ['8.6.0', false, 'first patch of the next minor without a floor'];

$failed = false;
foreach ($cases as [$version, $expected, $label]) {
    $actual = Semver::satisfies($version, $constraint);
    $ok = $actual === $expected;
    $failed = $failed || !$ok;
    printf("%s  %-7s %s (%s)\n", $ok ? 'ok  ' : 'FAIL', $version, $expected ? 'accepted' : 'rejected', $label);
}

if ($failed) {
    fwrite(STDERR, 'require.php does not match the declared patch floors: ' . $constraint . PHP_EOL);
    exit(1);
}

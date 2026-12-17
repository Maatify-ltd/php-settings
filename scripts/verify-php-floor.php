<?php

declare(strict_types=1);

// Verifies the ACTUAL installed interpreter patch against the minor's security
// patch floor (CI_WORKFLOW_STANDARD 7.1) and records it. A matrix label or a
// setup input is not evidence. Fails closed below the floor, on a minor
// without a floor, or when the version cannot be determined.

$floors = [80400 => 80427, 80500 => 80512];

$minorBase = intdiv(PHP_VERSION_ID, 100) * 100;
echo 'Installed PHP ' . PHP_VERSION . ' (PHP_VERSION_ID ' . PHP_VERSION_ID . ')' . PHP_EOL;

if (!isset($floors[$minorBase])) {
    fwrite(STDERR, 'PHP minor ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' has no declared floor and is outside the supported constraint.' . PHP_EOL);
    exit(1);
}
if (PHP_VERSION_ID < $floors[$minorBase]) {
    fwrite(STDERR, 'Installed PHP ' . PHP_VERSION . ' is below the patch floor of its minor.' . PHP_EOL);
    exit(1);
}

echo 'Patch floor satisfied.' . PHP_EOL;

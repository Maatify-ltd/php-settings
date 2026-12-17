<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Coding style baseline: PHP-FIG PER Coding Style 3.1 (std-php-coding-style).
//
// php-cs-fixer ships no @PER-CS3x1 set; its newest is @PER-CS3x0. The 3.0 set is
// used as-is (no rule is disabled or overridden, so no inherited coverage is
// removed) and the 3.1 deltas are verified by scripts/verify-per-cs-3-1.php,
// which `composer format:check` runs together with this fixer. See
// docs/verification/CODING_STYLE.md for the mapping.
$finder = Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/scripts', __DIR__ . '/examples'])
    ->append([__FILE__])
    ->name('*.php');

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS3x0' => true,
    ])
    ->setFinder($finder);

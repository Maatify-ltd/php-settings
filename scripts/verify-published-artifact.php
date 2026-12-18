<?php

declare(strict_types=1);

// Repository-owned Published Artifact Verification (PAV) CLI entry point
// (CI_WORKFLOW_STANDARD 10.2.0 §2.6, COMPOSER_PACKAGE_STANDARD 11.0.0 §26).
//
// Run ONLY after exact version X is externally published through the approved
// Composer distribution channel (public Packagist with GitHub dist).
//
// Usage:
//   php scripts/verify-published-artifact.php \
//     --target=1.0.0-rc.1 \
//     --qualified-sha=<40-hex-sha> \
//     --rav-evidence=<path-to-rav-evidence.json> \
//     --lead-acceptance-ref=<immutable-lead-acceptance-ref> \
//     [--expected-archive=git|composer] \
//     [--evidence-out=<path>] \
//     [--json]

require_once __DIR__ . '/lib/PublishedArtifactVerifier.php';

use Maatify\Settings\Tooling\PublishedArtifactVerifier;

$options = getopt('', [
    'target:',
    'qualified-sha:',
    'rav-evidence:',
    'lead-acceptance-ref:',
    'expected-archive::',
    'evidence-out::',
    'json',
]);
if (!is_array($options)) {
    fwrite(STDERR, "Failed to parse CLI arguments.\n");
    exit(64);
}

$target = isset($options['target']) && is_string($options['target']) ? $options['target'] : '';
$qualifiedSha = isset($options['qualified-sha']) && is_string($options['qualified-sha']) ? $options['qualified-sha'] : '';
$ravEvidence = isset($options['rav-evidence']) && is_string($options['rav-evidence']) ? $options['rav-evidence'] : '';
$leadAcceptanceRef = isset($options['lead-acceptance-ref']) && is_string($options['lead-acceptance-ref']) ? $options['lead-acceptance-ref'] : '';
$expectedArchive = isset($options['expected-archive']) && is_string($options['expected-archive']) && $options['expected-archive'] !== ''
    ? $options['expected-archive']
    : 'git';
$evidenceOut = isset($options['evidence-out']) && is_string($options['evidence-out']) && $options['evidence-out'] !== ''
    ? $options['evidence-out']
    : null;
$jsonOnly = array_key_exists('json', $options);

if ($target === '' || $qualifiedSha === '' || $ravEvidence === '' || $leadAcceptanceRef === '') {
    fwrite(
        STDERR,
        "Usage: php scripts/verify-published-artifact.php --target=<semver> --qualified-sha=<40-hex-sha> --rav-evidence=<path> --lead-acceptance-ref=<ref> [--expected-archive=git|composer] [--evidence-out=<path>] [--json]\n",
    );
    exit(64);
}

$verifier = new PublishedArtifactVerifier();
$report = $verifier->verify($target, $qualifiedSha, $ravEvidence, $leadAcceptanceRef, $expectedArchive, $evidenceOut);

if ($jsonOnly) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} else {
    $status = is_string($report['pav_integrity_status'] ?? null) ? $report['pav_integrity_status'] : 'NOT_PASS';
    echo sprintf("PAV Distribution Integrity — %s:%s\n", is_string($report['package'] ?? null) ? $report['package'] : 'unknown', $target);
    echo sprintf("Qualified SHA: %s\n", $qualifiedSha);
    echo sprintf("Expected Archive (selected before install): %s\n", $expectedArchive);
    echo sprintf("PAV Integrity Status: %s\n", $status);

    if (isset($report['installed_metadata']) && is_array($report['installed_metadata']) && $report['installed_metadata'] !== []) {
        $mode = is_string($report['installed_metadata']['observed_installation_source'] ?? null)
            ? $report['installed_metadata']['observed_installation_source']
            : 'unknown';
        $distRef = is_string($report['installed_metadata']['dist_reference'] ?? null)
            ? $report['installed_metadata']['dist_reference']
            : 'unknown';
        echo sprintf("Observed installation-source: %s (dist.reference=%s)\n", $mode, $distRef);
    }

    if ($evidenceOut !== null) {
        echo sprintf("Evidence written to: %s\n", $evidenceOut);
    }

    if (isset($report['errors']) && is_array($report['errors']) && $report['errors'] !== []) {
        echo "\nErrors:\n";
        foreach ($report['errors'] as $error) {
            if (is_string($error)) {
                echo '  * ' . $error . PHP_EOL;
            }
        }
    }
}

exit(($report['pav_integrity_status'] ?? 'NOT_PASS') === 'PASS' ? 0 : 1);

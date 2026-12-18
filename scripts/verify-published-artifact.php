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
//     --lead-acceptance-rav-sha256=<64-hex-sha256-of-rav-evidence> \
//     [--evidence-out=<path>] \
//     [--json]

require_once __DIR__ . '/lib/PublishedArtifactVerifier.php';

use Maatify\Settings\Tooling\PublishedArtifactVerifier;

$options = getopt('', [
    'target:',
    'qualified-sha:',
    'rav-evidence:',
    'lead-acceptance-ref:',
    'lead-acceptance-rav-sha256:',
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
$leadAcceptanceRavSha256 = isset($options['lead-acceptance-rav-sha256']) && is_string($options['lead-acceptance-rav-sha256']) ? $options['lead-acceptance-rav-sha256'] : '';
$evidenceOut = isset($options['evidence-out']) && is_string($options['evidence-out']) && $options['evidence-out'] !== ''
    ? $options['evidence-out']
    : null;
$jsonOnly = array_key_exists('json', $options);

if ($target === '' || $qualifiedSha === '' || $ravEvidence === '' || $leadAcceptanceRef === '' || $leadAcceptanceRavSha256 === '') {
    fwrite(
        STDERR,
        "Usage: php scripts/verify-published-artifact.php --target=<semver> --qualified-sha=<40-hex-sha> --rav-evidence=<path> --lead-acceptance-ref=<ref> --lead-acceptance-rav-sha256=<64-hex-sha256> [--evidence-out=<path>] [--json]\n",
    );
    exit(64);
}

$verifier = new PublishedArtifactVerifier();
$report = $verifier->verify($target, $qualifiedSha, $ravEvidence, $leadAcceptanceRef, $leadAcceptanceRavSha256, $evidenceOut);

if ($jsonOnly) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} else {
    $status = is_string($report['pav_integrity_status'] ?? null) ? $report['pav_integrity_status'] : 'NOT_PASS';
    echo sprintf("PAV Distribution Integrity — %s:%s\n", is_string($report['package'] ?? null) ? $report['package'] : 'unknown', $target);
    echo sprintf("Qualified SHA: %s\n", $qualifiedSha);
    echo sprintf("Approved Channel: %s (expected representation: git)\n", is_string($report['approved_channel'] ?? null) ? $report['approved_channel'] : 'unknown');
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

    if (is_string($report['installed_package_path'] ?? null)) {
        echo sprintf("Installed path: %s\n", $report['installed_package_path']);
    }

    if (($report['evidence_written'] ?? false) === true && is_string($report['evidence_path'] ?? null)) {
        $evSha = is_string($report['evidence_sha256'] ?? null) ? $report['evidence_sha256'] : 'unknown';
        echo sprintf("Evidence written to: %s (sha256=%s)\n", $report['evidence_path'], $evSha);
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

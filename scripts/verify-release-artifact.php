<?php

declare(strict_types=1);

// Repository-owned Release Artifact Verification (RAV) CLI entry point
// (CI_WORKFLOW_STANDARD 10.2.0 §§2.5–2.5.2).
//
// Usage:
//   php scripts/verify-release-artifact.php --target=1.0.0-rc.1 --sha=<40-hex-sha> [--repo=<path>] [--evidence-out=<path>] [--json]

require_once __DIR__ . '/lib/ReleaseArtifactVerifier.php';

use Maatify\Settings\Tooling\ReleaseArtifactVerifier;

$options = getopt('', ['target:', 'sha:', 'repo::', 'evidence-out::', 'json']);
if (!is_array($options)) {
    fwrite(STDERR, "Failed to parse CLI arguments.\n");
    exit(64);
}

$target = isset($options['target']) && is_string($options['target']) ? $options['target'] : '';
$sha = isset($options['sha']) && is_string($options['sha']) ? $options['sha'] : '';
$repo = isset($options['repo']) && is_string($options['repo']) && $options['repo'] !== ''
    ? $options['repo']
    : dirname(__DIR__);
$evidenceOut = isset($options['evidence-out']) && is_string($options['evidence-out']) && $options['evidence-out'] !== ''
    ? $options['evidence-out']
    : null;
$jsonOnly = array_key_exists('json', $options);

if ($target === '' || $sha === '') {
    fwrite(
        STDERR,
        "Usage: php scripts/verify-release-artifact.php --target=<semver> --sha=<40-hex-commit-sha> [--repo=<path>] [--evidence-out=<path>] [--json]\n",
    );
    exit(64);
}

$verifier = new ReleaseArtifactVerifier();
$report = $verifier->verify($repo, $target, $sha, $evidenceOut);

if ($jsonOnly) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} else {
    $status = is_string($report['mechanical_status'] ?? null) ? $report['mechanical_status'] : 'FAIL';
    $tree = is_string($report['candidate_tree_sha'] ?? null) ? $report['candidate_tree_sha'] : 'unresolved';
    echo sprintf("RAV Mechanical Verification — %s:%s\n", is_string($report['package'] ?? null) ? $report['package'] : 'unknown', $target);
    echo sprintf("Candidate SHA: %s (tree %s)\n", $sha, $tree);
    echo sprintf("Mechanical Status: %s\n", $status);
    echo "Qualification Status: NOT QUALIFIED BY MECHANICAL RUN ALONE (Lead semantic review of B components required)\n";

    if (isset($report['obligations']) && is_array($report['obligations'])) {
        echo "\nObligations:\n";
        foreach ($report['obligations'] as $id => $item) {
            if (!is_array($item)) {
                continue;
            }
            $comp = is_string($item['required_components'] ?? null) ? $item['required_components'] : '?';
            $mStatus = is_string($item['mechanical_status'] ?? null) ? $item['mechanical_status'] : '?';
            $sStatus = is_string($item['semantic_status'] ?? null) ? $item['semantic_status'] : '?';
            echo sprintf("  - %-17s [%s] mechanical=%-28s semantic=%s\n", (string) $id, $comp, $mStatus, $sStatus);
        }
    }

    if (isset($report['archives']) && is_array($report['archives'])) {
        $git = is_array($report['archives']['git'] ?? null) ? $report['archives']['git'] : [];
        $composer = is_array($report['archives']['composer'] ?? null) ? $report['archives']['composer'] : [];
        $gitSha = is_string($git['archive_sha256'] ?? null) ? $git['archive_sha256'] : 'n/a';
        $gitCount = is_int($git['file_count'] ?? null) ? $git['file_count'] : 0;
        $compSha = is_string($composer['archive_sha256'] ?? null) ? $composer['archive_sha256'] : 'n/a';
        $compCount = is_int($composer['file_count'] ?? null) ? $composer['file_count'] : 0;
        echo "\nArchives:\n";
        echo sprintf("  - git archive:      sha256=%s (%d files)\n", $gitSha, $gitCount);
        echo sprintf("  - composer archive: sha256=%s (%d files)\n", $compSha, $compCount);
    }

    if (isset($report['release_facing_hashes']) && is_array($report['release_facing_hashes'])) {
        echo "\nRelease-facing file SHA-256 (candidate / git / composer):\n";
        foreach ($report['release_facing_hashes'] as $file => $hashes) {
            if (!is_array($hashes)) {
                continue;
            }
            $cHash = is_string($hashes['candidate_sha256'] ?? null) ? $hashes['candidate_sha256'] : 'missing';
            echo sprintf("  - %-32s %s\n", (string) $file, $cHash);
        }
    }

    if (($report['evidence_written'] ?? false) === true && is_string($report['evidence_path'] ?? null)) {
        $evSha = is_string($report['evidence_sha256'] ?? null) ? $report['evidence_sha256'] : 'unknown';
        echo sprintf("\nEvidence written to: %s (sha256=%s)\n", $report['evidence_path'], $evSha);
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

exit(($report['mechanical_status'] ?? 'FAIL') === 'PASS' ? 0 : 1);

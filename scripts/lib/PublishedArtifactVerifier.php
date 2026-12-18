<?php

declare(strict_types=1);

namespace Maatify\Settings\Tooling;

use RuntimeException;

require_once __DIR__ . '/ReleaseArtifactPolicy.php';

/**
 * Repository-owned Published Artifact Verification (PAV) engine
 * (CI_WORKFLOW_STANDARD 10.2.0 §2.6, COMPOSER_PACKAGE_STANDARD 11.0.0 §26).
 *
 * Verifies an externally published exact version from the approved Composer distribution
 * channel (public Packagist with GitHub dist) inside a fresh external Composer root with
 * isolated temporary home and cache. Consumes retained RAV evidence as immutable input,
 * fixes the expected qualified archive representation before installation, proves actual
 * `installation-source === "dist"` from Composer's installed metadata (failing closed on
 * source fallback or missing dist), proves absence of prohibited governance/dev/secret
 * assets, and proves complete file-set and SHA-256 correspondence with the qualified tree.
 *
 * Source-only canonical delivery is NOT supported by this package's approved channel and
 * is always rejected fail-closed.
 */
final class PublishedArtifactVerifier
{
    /**
     * Executes end-to-end PAV against the approved public Packagist channel for an
     * externally published exact version.
     *
     * @return array<string, mixed>
     */
    public function verify(
        string $target,
        string $qualifiedSha,
        string $ravEvidencePath,
        string $leadAcceptanceRef,
        string $expectedArchive = 'git',
        ?string $evidenceOutPath = null,
    ): array {
        $inputCheck = $this->validateInputsAndRavEvidence(
            $target,
            $qualifiedSha,
            $ravEvidencePath,
            $leadAcceptanceRef,
            $expectedArchive,
        );

        if (!$inputCheck['ok']) {
            $report = $this->buildReport(
                target: $target,
                qualifiedSha: $qualifiedSha,
                expectedArchive: $expectedArchive,
                leadAcceptanceRef: $leadAcceptanceRef,
                pass: false,
                errors: $inputCheck['errors'],
            );
            if ($evidenceOutPath !== null && $evidenceOutPath !== '') {
                $this->writeEvidenceFile($evidenceOutPath, $report);
            }

            return $report;
        }

        $expectedFileHashes = $inputCheck['expected_file_hashes'];
        $workDir = ReleaseArtifactPolicy::createTempDir('maatify-pav-');

        try {
            $projectDir = $workDir . '/project';
            $composerHome = $workDir . '/composer-home';
            $composerCache = $workDir . '/composer-cache';

            foreach ([$projectDir, $composerHome, $composerCache] as $dir) {
                if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw new RuntimeException(sprintf('Unable to create PAV directory: %s', $dir));
                }
            }

            $isolatedEnv = ReleaseArtifactPolicy::cleanEnvironment([
                'COMPOSER_HOME' => $composerHome,
                'COMPOSER_CACHE_DIR' => $composerCache,
            ]);

            $manifest = [
                'name' => 'maatify/pav-isolated-consumer',
                'type' => 'project',
                'repositories' => [
                    ['packagist.org' => true],
                ],
                'require' => [
                    ReleaseArtifactPolicy::PACKAGE_NAME => $target,
                ],
                'minimum-stability' => 'stable',
                'prefer-stable' => true,
                'config' => [
                    'preferred-install' => 'dist',
                    'allow-plugins' => false,
                    'secure-http' => true,
                ],
            ];
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($projectDir . '/composer.json', $manifestJson . "\n") === false) {
                throw new RuntimeException('Unable to write isolated PAV composer.json.');
            }

            $composerVersionCmd = ReleaseArtifactPolicy::runCommand(['composer', '--version'], $projectDir, $isolatedEnv);
            $composerVersion = trim($composerVersionCmd['stdout']);

            $configListCmd = ReleaseArtifactPolicy::runCommand(['composer', 'config', '--list', '--no-interaction'], $projectDir, $isolatedEnv);
            $effectiveConfig = trim($configListCmd['stdout']);

            $errors = [];
            $channelMeta = [];
            $installedMeta = [];
            $treeVerification = [];

            // 1. Query approved channel metadata for exact package/version BEFORE install
            $showCmd = ReleaseArtifactPolicy::runCommand(
                ['composer', 'show', ReleaseArtifactPolicy::PACKAGE_NAME, $target, '--all', '--format=json', '--no-interaction'],
                $projectDir,
                $isolatedEnv,
            );
            if ($showCmd['exit_code'] !== 0) {
                $errors[] = sprintf(
                    'Approved channel failed to resolve %s:%s (%s).',
                    ReleaseArtifactPolicy::PACKAGE_NAME,
                    $target,
                    trim($showCmd['stderr'] . ' ' . $showCmd['stdout']),
                );
            } else {
                $decodedShow = json_decode($showCmd['stdout'], true);
                if (!is_array($decodedShow)) {
                    $errors[] = 'Channel metadata from composer show is not valid JSON.';
                } else {
                    $channelEval = $this->evaluateChannelMetadata($decodedShow, $target, $qualifiedSha);
                    $channelMeta = $channelEval['details'];
                    foreach ($channelEval['errors'] as $err) {
                        $errors[] = $err;
                    }
                }
            }

            // 2. Install exact package/version from approved channel into clean isolated root
            $installedPath = $projectDir . '/vendor/' . ReleaseArtifactPolicy::PACKAGE_NAME;
            if ($errors === []) {
                $installCmd = ReleaseArtifactPolicy::runCommand(
                    ['composer', 'update', '--prefer-dist', '--no-interaction', '--no-progress', '--no-scripts'],
                    $projectDir,
                    $isolatedEnv,
                );
                if ($installCmd['exit_code'] !== 0) {
                    $errors[] = 'Isolated Composer install failed: ' . trim($installCmd['stderr'] . ' ' . $installCmd['stdout']);
                } else {
                    $installedJsonPath = $projectDir . '/vendor/composer/installed.json';
                    $installedRaw = @file_get_contents($installedJsonPath);
                    $decodedInstalled = is_string($installedRaw) ? json_decode($installedRaw, true) : null;
                    if (!is_array($decodedInstalled)) {
                        $errors[] = 'Unable to read valid JSON from vendor/composer/installed.json.';
                    } else {
                        $installedEval = $this->evaluateInstalledMetadata($decodedInstalled, $target, $qualifiedSha);
                        $installedMeta = $installedEval['details'];
                        foreach ($installedEval['errors'] as $err) {
                            $errors[] = $err;
                        }
                    }

                    if (is_dir($installedPath)) {
                        $treeCheck = $this->evaluateInstalledTree($installedPath, $expectedFileHashes);
                        $treeVerification = $treeCheck['details'];
                        foreach ($treeCheck['errors'] as $err) {
                            $errors[] = $err;
                        }
                    } else {
                        $errors[] = sprintf('Expected installed package directory does not exist: %s', $installedPath);
                    }
                }
            }

            $report = $this->buildReport(
                target: $target,
                qualifiedSha: $qualifiedSha,
                expectedArchive: $expectedArchive,
                leadAcceptanceRef: $leadAcceptanceRef,
                pass: $errors === [],
                errors: $errors,
                composerVersion: $composerVersion,
                effectiveConfig: $effectiveConfig,
                channelMetadata: $channelMeta,
                installedMetadata: $installedMeta,
                treeVerification: $treeVerification,
            );

            if ($evidenceOutPath !== null && $evidenceOutPath !== '') {
                $this->writeEvidenceFile($evidenceOutPath, $report);
            }

            return $report;
        } finally {
            ReleaseArtifactPolicy::removeDirectory($workDir);
        }
    }

    /**
     * Validates PAV inputs and retained RAV evidence BEFORE installation (fail closed).
     *
     * @return array{ok: bool, errors: list<string>, expected_file_hashes: array<string, string>}
     */
    public function validateInputsAndRavEvidence(
        string $target,
        string $qualifiedSha,
        string $ravEvidencePath,
        string $leadAcceptanceRef,
        string $expectedArchive = 'git',
    ): array {
        $errors = [];

        if (!ReleaseArtifactPolicy::isValidSemverTarget($target)) {
            $errors[] = sprintf('Invalid exact SemVer target "%s".', $target);
        }
        if (!ReleaseArtifactPolicy::isValidCommitSha($qualifiedSha)) {
            $errors[] = sprintf('Invalid qualified SHA "%s": exact 40-character lowercase hex SHA required.', $qualifiedSha);
        }
        if (trim($leadAcceptanceRef) === '') {
            $errors[] = 'Missing required Lead acceptance reference (--lead-acceptance-ref); PAV requires retained qualification acceptance input.';
        }
        if (!in_array($expectedArchive, ['git', 'composer'], true)) {
            $errors[] = sprintf('Invalid expected archive selector "%s": must be "git" or "composer" determined before installation.', $expectedArchive);
        }

        if (!is_file($ravEvidencePath)) {
            $errors[] = sprintf('Retained RAV evidence file does not exist: %s', $ravEvidencePath);

            return ['ok' => false, 'errors' => $errors, 'expected_file_hashes' => []];
        }

        $raw = @file_get_contents($ravEvidencePath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            $errors[] = sprintf('Retained RAV evidence file is not valid JSON: %s', $ravEvidencePath);

            return ['ok' => false, 'errors' => $errors, 'expected_file_hashes' => []];
        }

        if (($decoded['evidence_kind'] ?? null) !== 'CENTRAL_RAV_MECHANICAL') {
            $errors[] = 'Retained RAV evidence has invalid or missing evidence_kind.';
        }
        if (($decoded['package'] ?? null) !== ReleaseArtifactPolicy::PACKAGE_NAME) {
            $errors[] = sprintf('Retained RAV evidence package mismatch (expected "%s").', ReleaseArtifactPolicy::PACKAGE_NAME);
        }
        if (($decoded['target'] ?? null) !== $target) {
            $errors[] = sprintf('Retained RAV evidence target mismatch (expected "%s").', $target);
        }
        if (($decoded['candidate_sha'] ?? null) !== $qualifiedSha) {
            $errors[] = sprintf('Retained RAV evidence candidate_sha mismatch (expected "%s").', $qualifiedSha);
        }
        if (($decoded['mechanical_status'] ?? null) !== 'PASS') {
            $errors[] = 'Retained RAV evidence mechanical_status is not PASS.';
        }

        $expectedFileHashes = [];
        $archives = $decoded['archives'] ?? null;
        $selectedArchive = is_array($archives) ? ($archives[$expectedArchive] ?? null) : null;
        $rawHashes = is_array($selectedArchive) ? ($selectedArchive['file_hashes'] ?? null) : null;

        if (!is_array($rawHashes) || $rawHashes === []) {
            $errors[] = sprintf('Retained RAV evidence is missing complete file_hashes for expected archive "%s".', $expectedArchive);
        } else {
            foreach ($rawHashes as $path => $digest) {
                if (!is_string($path) || !is_string($digest) || preg_match('/^[0-9a-f]{64}$/', $digest) !== 1) {
                    $errors[] = 'Retained RAV evidence contains malformed file hash entry.';
                    break;
                }
                $prohibited = ReleaseArtifactPolicy::prohibitedPathReason($path);
                if ($prohibited !== null) {
                    $errors[] = sprintf('Retained RAV evidence expected archive contains prohibited path "%s" (%s).', $path, $prohibited);
                }
                $expectedFileHashes[$path] = $digest;
            }
        }

        ksort($expectedFileHashes, SORT_STRING);

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'expected_file_hashes' => $errors === [] ? $expectedFileHashes : [],
        ];
    }

    /**
     * Evaluates channel metadata (`composer show <pkg> <ver> --all --format=json`) fail-closed.
     *
     * @param array<mixed, mixed> $metadata
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function evaluateChannelMetadata(array $metadata, string $target, string $qualifiedSha): array
    {
        $errors = [];

        $name = is_string($metadata['name'] ?? null) ? $metadata['name'] : null;
        if ($name !== ReleaseArtifactPolicy::PACKAGE_NAME) {
            $errors[] = sprintf('Channel metadata package name mismatch: expected "%s", got "%s".', ReleaseArtifactPolicy::PACKAGE_NAME, $name ?? 'null');
        }

        $dist = is_array($metadata['dist'] ?? null) ? $metadata['dist'] : null;
        $source = is_array($metadata['source'] ?? null) ? $metadata['source'] : null;

        $distType = $dist !== null && is_string($dist['type'] ?? null) ? $dist['type'] : null;
        $distUrl = $dist !== null && is_string($dist['url'] ?? null) ? $dist['url'] : null;
        $distRef = $dist !== null && is_string($dist['reference'] ?? null) ? $dist['reference'] : null;
        $sourceRef = $source !== null && is_string($source['reference'] ?? null) ? $source['reference'] : null;

        if ($dist === null || $distType === null || $distType === '' || $distUrl === null || $distUrl === '') {
            $errors[] = 'Approved channel metadata does not expose a valid dist archive; source-only delivery is not authorized.';
        }
        if ($distRef === null || $distRef === '') {
            $errors[] = 'Approved channel dist metadata is missing dist.reference; fail closed.';
        } elseif ($distRef !== $qualifiedSha) {
            $errors[] = sprintf('Channel dist.reference "%s" does not match qualified SHA "%s".', $distRef, $qualifiedSha);
        }

        if ($sourceRef !== null && $sourceRef !== '' && $sourceRef !== $qualifiedSha) {
            $errors[] = sprintf('Channel source.reference "%s" does not match qualified SHA "%s".', $sourceRef, $qualifiedSha);
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'target' => $target,
                'dist_exposed' => $dist !== null,
                'dist_type' => $distType,
                'dist_url' => $distUrl,
                'dist_reference' => $distRef,
                'source_reference' => $sourceRef,
            ],
        ];
    }

    /**
     * Evaluates `vendor/composer/installed.json` to prove exact version, actual
     * `installation-source === "dist"` (rejecting source fallback), and qualified SHA match.
     *
     * @param array<mixed, mixed> $installedJson
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function evaluateInstalledMetadata(array $installedJson, string $target, string $qualifiedSha): array
    {
        $errors = [];
        $packages = is_array($installedJson['packages'] ?? null) ? $installedJson['packages'] : [];

        $entry = null;
        foreach ($packages as $pkg) {
            if (is_array($pkg) && ($pkg['name'] ?? null) === ReleaseArtifactPolicy::PACKAGE_NAME) {
                $entry = $pkg;
                break;
            }
        }

        if ($entry === null) {
            return [
                'ok' => false,
                'errors' => [sprintf('Package "%s" not found in vendor/composer/installed.json.', ReleaseArtifactPolicy::PACKAGE_NAME)],
                'details' => [],
            ];
        }

        $rawVersion = is_string($entry['version'] ?? null) ? $entry['version'] : null;
        $normalizedVersion = $rawVersion !== null ? ltrim($rawVersion, 'vV') : null;
        if ($normalizedVersion !== $target) {
            $errors[] = sprintf('Installed version "%s" does not match exact target "%s".', $rawVersion ?? 'null', $target);
        }

        $installSource = is_string($entry['installation-source'] ?? null) ? $entry['installation-source'] : null;
        if ($installSource !== 'dist') {
            $errors[] = sprintf(
                'Observed installation-source is "%s"; expected "dist" (fallback to source or missing installation-source fails closed).',
                $installSource ?? 'missing',
            );
        }

        $dist = is_array($entry['dist'] ?? null) ? $entry['dist'] : null;
        $source = is_array($entry['source'] ?? null) ? $entry['source'] : null;

        $distType = $dist !== null && is_string($dist['type'] ?? null) ? $dist['type'] : null;
        $distUrl = $dist !== null && is_string($dist['url'] ?? null) ? $dist['url'] : null;
        $distRef = $dist !== null && is_string($dist['reference'] ?? null) ? $dist['reference'] : null;
        $sourceRef = $source !== null && is_string($source['reference'] ?? null) ? $source['reference'] : null;

        if ($distType === null || $distType === '' || $distUrl === null || $distUrl === '' || $distRef === null || $distRef === '') {
            $errors[] = 'Installed package metadata is missing complete dist type/url/reference.';
        } elseif ($distRef !== $qualifiedSha) {
            $errors[] = sprintf('Installed dist.reference "%s" does not match qualified SHA "%s".', $distRef, $qualifiedSha);
        }

        if ($sourceRef !== null && $sourceRef !== '' && $sourceRef !== $qualifiedSha) {
            $errors[] = sprintf('Installed source.reference "%s" does not match qualified SHA "%s".', $sourceRef, $qualifiedSha);
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'installed_version' => $rawVersion,
                'observed_installation_source' => $installSource,
                'dist_type' => $distType,
                'dist_url' => $distUrl,
                'dist_reference' => $distRef,
                'source_reference' => $sourceRef,
            ],
        ];
    }

    /**
     * Evaluates the actual installed package directory against required files,
     * prohibited governance/dev/secret classes, and exact pre-selected RAV file hashes.
     *
     * @param array<string, string> $expectedFileHashes
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function evaluateInstalledTree(string $installedPackageDir, array $expectedFileHashes): array
    {
        $errors = [];

        if (!is_dir($installedPackageDir)) {
            return [
                'ok' => false,
                'errors' => [sprintf('Installed package directory does not exist: %s', $installedPackageDir)],
                'details' => [],
            ];
        }

        $actualHashes = ReleaseArtifactPolicy::hashDirectory($installedPackageDir);

        // 1. Direct absence proof of prohibited governance/dev/secret paths (COMPOSER_PACKAGE_STANDARD §26)
        foreach (array_keys($actualHashes) as $path) {
            $prohibited = ReleaseArtifactPolicy::prohibitedPathReason($path);
            if ($prohibited !== null) {
                $errors[] = sprintf('Installed dist contains prohibited path "%s" (%s).', $path, $prohibited);
            }
        }

        // 2. Presence of every required consumer and release-facing file
        foreach (ReleaseArtifactPolicy::REQUIRED_FILES as $required) {
            if (!array_key_exists($required, $actualHashes)) {
                $errors[] = sprintf('Installed dist is missing required file "%s".', $required);
            }
        }

        // 3. Complete 1-to-1 file-set and SHA-256 byte correspondence with expected qualified archive
        $missingFromInstalled = array_diff_key($expectedFileHashes, $actualHashes);
        foreach (array_keys($missingFromInstalled) as $missingPath) {
            $errors[] = sprintf('Installed dist is missing qualified file "%s".', $missingPath);
        }

        $unexpectedInInstalled = array_diff_key($actualHashes, $expectedFileHashes);
        foreach (array_keys($unexpectedInInstalled) as $extraPath) {
            $errors[] = sprintf('Installed dist contains unexpected file "%s" not in qualified archive.', $extraPath);
        }

        $mismatchedFiles = [];
        foreach ($expectedFileHashes as $path => $expectedDigest) {
            if (array_key_exists($path, $actualHashes) && $actualHashes[$path] !== $expectedDigest) {
                $mismatchedFiles[] = $path;
                $errors[] = sprintf('Installed dist file "%s" SHA-256 does not match qualified archive.', $path);
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'installed_file_count' => count($actualHashes),
                'expected_file_count' => count($expectedFileHashes),
                'missing_file_count' => count($missingFromInstalled),
                'unexpected_file_count' => count($unexpectedInInstalled),
                'mismatched_file_count' => count($mismatchedFiles),
                'prohibited_paths_absent' => !array_any(
                    array_keys($actualHashes),
                    static fn(string $path): bool => ReleaseArtifactPolicy::prohibitedPathReason($path) !== null,
                ),
            ],
        ];
    }

    /**
     * @param list<string> $errors
     * @param array<string, mixed> $channelMetadata
     * @param array<string, mixed> $installedMetadata
     * @param array<string, mixed> $treeVerification
     * @return array<string, mixed>
     */
    private function buildReport(
        string $target,
        string $qualifiedSha,
        string $expectedArchive,
        string $leadAcceptanceRef,
        bool $pass,
        array $errors,
        ?string $composerVersion = null,
        ?string $effectiveConfig = null,
        array $channelMetadata = [],
        array $installedMetadata = [],
        array $treeVerification = [],
    ): array {
        return [
            'evidence_kind' => 'CENTRAL_PAV',
            'package' => ReleaseArtifactPolicy::PACKAGE_NAME,
            'target' => $target,
            'qualified_sha' => $qualifiedSha,
            'approved_channel' => ReleaseArtifactPolicy::DEFAULT_CHANNEL,
            'expected_archive_selected_before_install' => $expectedArchive,
            'lead_acceptance_ref' => $leadAcceptanceRef,
            'pav_integrity_status' => $pass ? 'PASS' : 'NOT_PASS',
            'publication_state_notice' => 'PAV evaluates published-artifact distribution integrity only and does not own or redefine Publication State. Contradictory availability evidence triggers canonical Publication-State RE-VERIFY.',
            'composer_version' => $composerVersion,
            'effective_config' => $effectiveConfig,
            'channel_metadata' => $channelMetadata,
            'installed_metadata' => $installedMetadata,
            'tree_verification' => $treeVerification,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function writeEvidenceFile(string $path, array $report): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create directory for PAV evidence output: %s', $dir));
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException(sprintf('Unable to write PAV evidence file: %s', $path));
        }
    }
}

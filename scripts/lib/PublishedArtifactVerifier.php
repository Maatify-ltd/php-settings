<?php

declare(strict_types=1);

namespace Maatify\Settings\Tooling;

use Closure;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/ReleaseArtifactPolicy.php';

/**
 * Repository-owned Published Artifact Verification (PAV) engine
 * (CI_WORKFLOW_STANDARD 10.2.0 §2.6, COMPOSER_PACKAGE_STANDARD 11.0.0 §26).
 *
 * Verifies an externally published exact version from the approved Composer distribution
 * channel (public Packagist with GitHub dist) inside a fresh external Composer root with
 * isolated temporary home and cache and full `COMPOSER*`/`GIT_*` env sanitization.
 *
 * Consumes the complete retained RAV evidence as immutable input (verifying both archives,
 * all mechanical A obligations, release-facing hash consistency, and exact SHA-256 binding
 * to the Lead's recorded acceptance), fixes the channel-corresponding GitHub VCS (`git`)
 * archive representation before installation, verifies effective Composer config and
 * channel metadata, proves actual `installation-source === "dist"` reconciled with
 * pre-install metadata, proves absence of prohibited assets, and retains full installed
 * path and content hash evidence.
 *
 * Source-only canonical delivery is NOT supported by this package's approved channel and
 * is always rejected fail-closed.
 */
final class PublishedArtifactVerifier
{
    /**
     * Approved channel (Packagist + GitHub dist) corresponds deterministically to the
     * VCS (`git`) archive representation from retained RAV evidence.
     */
    private const CHANNEL_ARCHIVE_KEY = 'git';

    /** @var Closure(list<string>, string, array<string, string>): array{exit_code: int, stdout: string, stderr: string} */
    private readonly Closure $commandRunner;

    /**
     * @param (Closure(list<string>, string, array<string, string>): array{exit_code: int, stdout: string, stderr: string})|null $commandRunner
     */
    public function __construct(?Closure $commandRunner = null)
    {
        $this->commandRunner = $commandRunner ?? ReleaseArtifactPolicy::runCommand(...);
    }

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
        string $leadAcceptanceRavSha256,
        ?string $evidenceOutPath = null,
    ): array {
        $inputCheck = $this->validateInputsAndRavEvidence(
            $target,
            $qualifiedSha,
            $ravEvidencePath,
            $leadAcceptanceRef,
            $leadAcceptanceRavSha256,
        );

        if (!$inputCheck['ok']) {
            return $this->finalizeReport(
                $this->buildReport(
                    target: $target,
                    qualifiedSha: $qualifiedSha,
                    leadAcceptanceRef: $leadAcceptanceRef,
                    ravEvidenceSha256: $inputCheck['rav_evidence_sha256'],
                    pass: false,
                    errors: $inputCheck['errors'],
                ),
                $evidenceOutPath,
            );
        }

        $expectedFileHashes = $inputCheck['expected_file_hashes'];
        $ravEvidenceSha256 = $inputCheck['rav_evidence_sha256'];
        $workDir = null;

        try {
            $workDir = ReleaseArtifactPolicy::createTempDir('maatify-pav-');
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

            $manifest = $this->buildIsolatedProjectManifest($target);
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($projectDir . '/composer.json', $manifestJson . "\n") === false) {
                throw new RuntimeException('Unable to write isolated PAV composer.json.');
            }

            $errors = [];
            $channelMeta = [];
            $installedMeta = [];
            $treeVerification = [];
            $installedPackagePath = null;

            // 1. Verify Composer version, isolated manifest schema, and effective configuration before resolution
            $composerVersionCmd = ($this->commandRunner)(['composer', '--version'], $projectDir, $isolatedEnv);
            $composerVersion = trim($composerVersionCmd['stdout']);
            if ($composerVersionCmd['exit_code'] !== 0 || $composerVersion === '') {
                $errors[] = 'Unable to determine Composer version in isolated PAV root: ' . trim($composerVersionCmd['stderr']);
            }

            $validateCmd = ($this->commandRunner)(['composer', 'validate', '--no-check-publish', '--no-interaction'], $projectDir, $isolatedEnv);
            if ($validateCmd['exit_code'] !== 0) {
                $errors[] = 'Isolated PAV composer.json failed schema validation: ' . trim($validateCmd['stderr'] . ' ' . $validateCmd['stdout']);
            }

            $configListCmd = ($this->commandRunner)(['composer', 'config', '--list', '--no-interaction'], $projectDir, $isolatedEnv);
            $effectiveConfig = trim($configListCmd['stdout']);
            if ($configListCmd['exit_code'] !== 0) {
                $errors[] = 'Failed to inspect effective Composer configuration: ' . trim($configListCmd['stderr']);
            } else {
                $configEval = $this->evaluateEffectiveConfig($effectiveConfig);
                foreach ($configEval['errors'] as $err) {
                    $errors[] = $err;
                }
            }

            // 2. Query approved channel metadata for exact package/version BEFORE install
            if ($errors === []) {
                $showCmd = ($this->commandRunner)(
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
            }

            // 3. Install exact package/version from approved channel into clean isolated root
            $installedPath = $projectDir . '/vendor/' . ReleaseArtifactPolicy::PACKAGE_NAME;
            if ($errors === []) {
                $installCmd = ($this->commandRunner)(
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
                        $installedEval = $this->evaluateInstalledMetadata($decodedInstalled, $target, $qualifiedSha, $channelMeta);
                        $installedMeta = $installedEval['details'];
                        foreach ($installedEval['errors'] as $err) {
                            $errors[] = $err;
                        }
                    }

                    if (is_dir($installedPath)) {
                        $installedPackagePath = $installedPath;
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

            return $this->finalizeReport(
                $this->buildReport(
                    target: $target,
                    qualifiedSha: $qualifiedSha,
                    leadAcceptanceRef: $leadAcceptanceRef,
                    ravEvidenceSha256: $ravEvidenceSha256,
                    pass: $errors === [],
                    errors: $errors,
                    composerVersion: $composerVersion !== '' ? $composerVersion : null,
                    effectiveConfig: $effectiveConfig !== '' ? $effectiveConfig : null,
                    channelMetadata: $channelMeta,
                    installedMetadata: $installedMeta,
                    installedPackagePath: $installedPackagePath,
                    treeVerification: $treeVerification,
                ),
                $evidenceOutPath,
            );
        } catch (Throwable $e) {
            return $this->finalizeReport(
                $this->buildReport(
                    target: $target,
                    qualifiedSha: $qualifiedSha,
                    leadAcceptanceRef: $leadAcceptanceRef,
                    ravEvidenceSha256: $ravEvidenceSha256,
                    pass: false,
                    errors: ['Unexpected PAV verification exception: ' . $e->getMessage()],
                ),
                $evidenceOutPath,
            );
        } finally {
            if ($workDir !== null) {
                ReleaseArtifactPolicy::removeDirectory($workDir);
            }
        }
    }

    /**
     * Builds the Composer manifest for the isolated external PAV project root.
     * Uses default public Packagist (omitting custom repositories) inside an isolated
     * COMPOSER_HOME/COMPOSER_CACHE_DIR with stripped COMPOSER* overrides.
     *
     * @return array<string, mixed>
     */
    public function buildIsolatedProjectManifest(string $target): array
    {
        return [
            'name' => 'maatify/pav-isolated-consumer',
            'description' => 'Isolated external Composer root for Published Artifact Verification.',
            'type' => 'project',
            'license' => 'proprietary',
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
    }

    /**
     * Validates PAV inputs and the COMPLETE retained RAV evidence BEFORE installation
     * (both archives, all mechanical A obligations, release-facing hash consistency,
     * required files, zero prohibited paths, and exact SHA-256 binding to Lead acceptance).
     *
     * @return array{ok: bool, errors: list<string>, rav_evidence_sha256: ?string, expected_file_hashes: array<string, string>}
     */
    public function validateInputsAndRavEvidence(
        string $target,
        string $qualifiedSha,
        string $ravEvidencePath,
        string $leadAcceptanceRef,
        string $leadAcceptanceRavSha256,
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
        if (preg_match('/^[0-9a-f]{64}$/', $leadAcceptanceRavSha256) !== 1) {
            $errors[] = 'Invalid --lead-acceptance-rav-sha256: exact 64-character lowercase SHA-256 of the Lead-accepted RAV evidence file is required.';
        }

        if (!is_file($ravEvidencePath)) {
            $errors[] = sprintf('Retained RAV evidence file does not exist: %s', $ravEvidencePath);

            return ['ok' => false, 'errors' => $errors, 'rav_evidence_sha256' => null, 'expected_file_hashes' => []];
        }

        // Single atomic read: hash and decode the EXACT same in-memory bytes (no TOCTOU window).
        $raw = @file_get_contents($ravEvidencePath);
        if (!is_string($raw)) {
            $errors[] = sprintf('Unable to read retained RAV evidence file: %s', $ravEvidencePath);

            return ['ok' => false, 'errors' => $errors, 'rav_evidence_sha256' => null, 'expected_file_hashes' => []];
        }

        $actualRavSha256 = hash('sha256', $raw);
        if (preg_match('/^[0-9a-f]{64}$/', $leadAcceptanceRavSha256) === 1 && $actualRavSha256 !== $leadAcceptanceRavSha256) {
            $errors[] = sprintf(
                'Retained RAV evidence SHA-256 (%s) does not match --lead-acceptance-rav-sha256 (%s).',
                $actualRavSha256,
                $leadAcceptanceRavSha256,
            );
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $errors[] = sprintf('Retained RAV evidence file is not valid JSON: %s', $ravEvidencePath);

            return ['ok' => false, 'errors' => $errors, 'rav_evidence_sha256' => $actualRavSha256, 'expected_file_hashes' => []];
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
        if (!is_string($decoded['candidate_tree_sha'] ?? null) || !ReleaseArtifactPolicy::isValidCommitSha($decoded['candidate_tree_sha'])) {
            $errors[] = 'Retained RAV evidence is missing a valid 40-character candidate_tree_sha.';
        }
        if (($decoded['mechanical_status'] ?? null) !== 'PASS') {
            $errors[] = 'Retained RAV evidence mechanical_status is not PASS.';
        }

        // Verify all 7 mechanical A obligations passed
        $obligations = $decoded['obligations'] ?? null;
        if (!is_array($obligations)) {
            $errors[] = 'Retained RAV evidence is missing obligations map.';
        } else {
            foreach (ReleaseArtifactPolicy::MECHANICAL_OBLIGATIONS as $obligationId) {
                $entry = $obligations[$obligationId] ?? null;
                if (!is_array($entry) || ($entry['mechanical_status'] ?? null) !== 'PASS') {
                    $errors[] = sprintf('Retained RAV evidence obligation "%s" is missing or not PASS.', $obligationId);
                }
            }
        }

        // Verify BOTH archives (git and composer) completely
        $archives = $decoded['archives'] ?? null;
        $validatedArchiveHashes = [
            'git' => [],
            'composer' => [],
        ];
        if (!is_array($archives)) {
            $errors[] = 'Retained RAV evidence is missing archives section.';
        } else {
            foreach (['git', 'composer'] as $archiveKey) {
                $archive = $archives[$archiveKey] ?? null;
                if (!is_array($archive)) {
                    $errors[] = sprintf('Retained RAV evidence is missing "%s" archive record.', $archiveKey);
                    continue;
                }
                if (!is_string($archive['archive_sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $archive['archive_sha256']) !== 1) {
                    $errors[] = sprintf('Retained RAV evidence "%s" archive is missing a valid SHA-256 digest.', $archiveKey);
                }
                $rawHashes = $archive['file_hashes'] ?? null;
                $fileCount = $archive['file_count'] ?? null;
                if (!is_array($rawHashes) || $rawHashes === []) {
                    $errors[] = sprintf('Retained RAV evidence "%s" archive is missing file_hashes.', $archiveKey);
                    continue;
                }
                if (!is_int($fileCount) || $fileCount !== count($rawHashes)) {
                    $errors[] = sprintf('Retained RAV evidence "%s" archive file_count does not match file_hashes count.', $archiveKey);
                }

                $cleanHashes = [];
                foreach ($rawHashes as $path => $digest) {
                    if (!is_string($path) || !is_string($digest) || preg_match('/^[0-9a-f]{64}$/', $digest) !== 1) {
                        $errors[] = sprintf('Retained RAV evidence "%s" archive contains malformed file hash entry.', $archiveKey);
                        break;
                    }
                    $prohibited = ReleaseArtifactPolicy::prohibitedPathReason($path);
                    if ($prohibited !== null) {
                        $errors[] = sprintf('Retained RAV evidence "%s" archive contains prohibited path "%s" (%s).', $archiveKey, $path, $prohibited);
                    }
                    $cleanHashes[$path] = $digest;
                }

                foreach (ReleaseArtifactPolicy::REQUIRED_FILES as $requiredFile) {
                    if (!array_key_exists($requiredFile, $cleanHashes)) {
                        $errors[] = sprintf('Retained RAV evidence "%s" archive is missing required file "%s".', $archiveKey, $requiredFile);
                    }
                }

                ksort($cleanHashes, SORT_STRING);
                $validatedArchiveHashes[$archiveKey] = $cleanHashes;
            }
        }

        // Verify release_facing_hashes completeness and consistency with both archives
        $releaseFacing = $decoded['release_facing_hashes'] ?? null;
        if (!is_array($releaseFacing)) {
            $errors[] = 'Retained RAV evidence is missing release_facing_hashes.';
        } else {
            foreach (ReleaseArtifactPolicy::RELEASE_FACING_FILES as $rfFile) {
                $rfEntry = $releaseFacing[$rfFile] ?? null;
                if (!is_array($rfEntry)) {
                    $errors[] = sprintf('Retained RAV evidence release_facing_hashes is missing "%s".', $rfFile);
                    continue;
                }
                $candHash = $rfEntry['candidate_sha256'] ?? null;
                $gitHash = $rfEntry['git_archive_sha256'] ?? null;
                $compHash = $rfEntry['composer_archive_sha256'] ?? null;
                if (
                    !is_string($candHash) || preg_match('/^[0-9a-f]{64}$/', $candHash) !== 1
                    || !is_string($gitHash) || preg_match('/^[0-9a-f]{64}$/', $gitHash) !== 1
                    || !is_string($compHash) || preg_match('/^[0-9a-f]{64}$/', $compHash) !== 1
                ) {
                    $errors[] = sprintf('Retained RAV evidence release_facing_hashes for "%s" has missing or invalid SHA-256 digests.', $rfFile);
                    continue;
                }
                if (($validatedArchiveHashes['git'][$rfFile] ?? null) !== $gitHash) {
                    $errors[] = sprintf('Retained RAV evidence release_facing_hashes git_archive_sha256 for "%s" does not match git archive file_hashes.', $rfFile);
                }
                if (($validatedArchiveHashes['composer'][$rfFile] ?? null) !== $compHash) {
                    $errors[] = sprintf('Retained RAV evidence release_facing_hashes composer_archive_sha256 for "%s" does not match composer archive file_hashes.', $rfFile);
                }
                if ($candHash !== $gitHash || $candHash !== $compHash) {
                    $errors[] = sprintf('Retained RAV evidence release_facing_hashes for "%s" diverges between candidate tree and archives.', $rfFile);
                }
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'rav_evidence_sha256' => $actualRavSha256,
            'expected_file_hashes' => $errors === [] ? $validatedArchiveHashes[self::CHANNEL_ARCHIVE_KEY] : [],
        ];
    }

    /**
     * Verifies effective Composer configuration from `composer config --list` before resolution:
     * preferred-install=dist, secure-http=true, Packagist enabled on repo.packagist.org,
     * and no unexpected custom repositories.
     *
     * @return array{ok: bool, errors: list<string>}
     */
    public function evaluateEffectiveConfig(string $configListOutput): array
    {
        $errors = [];
        $normalized = str_replace("\r\n", "\n", $configListOutput);

        if (preg_match('/^\[preferred-install\]\s+dist$/m', $normalized) !== 1) {
            $errors[] = 'Effective Composer configuration does not set preferred-install exactly to dist.';
        }
        if (preg_match('/^\[secure-http\]\s+true$/m', $normalized) !== 1) {
            $errors[] = 'Effective Composer configuration does not keep secure-http enabled (true).';
        }
        if (preg_match('/^\[repositories\.packagist\.org\.type\]\s+composer$/m', $normalized) !== 1) {
            $errors[] = 'Effective Composer configuration does not define packagist.org as a composer repository.';
        }
        if (preg_match('/^\[repositories\.packagist\.org\.url\]\s+https:\/\/repo\.packagist\.org$/m', $normalized) !== 1) {
            $errors[] = 'Effective Composer configuration does not resolve packagist.org strictly from https://repo.packagist.org.';
        }

        // Reject any non-packagist repository overrides in effective config
        if (preg_match_all('/^\[repositories\.([^\]]+)\]/m', $normalized, $repoMatches) !== false) {
            foreach (array_unique($repoMatches[1]) as $repoEntry) {
                if (!str_starts_with($repoEntry, 'packagist.org.')) {
                    $errors[] = sprintf('Unexpected non-Packagist repository config "[repositories.%s]" detected.', $repoEntry);
                }
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * Evaluates channel metadata (`composer show <pkg> <ver> --all --format=json`) fail-closed:
     * proves exact package, exact returned version, GitHub dist exposure (type=zip, approved
     * Maatify-ltd/php-settings URL prefix), and exact qualified SHA reference.
     *
     * @param array<mixed> $metadata
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function evaluateChannelMetadata(array $metadata, string $target, string $qualifiedSha): array
    {
        $errors = [];

        $name = is_string($metadata['name'] ?? null) ? $metadata['name'] : null;
        if ($name !== ReleaseArtifactPolicy::PACKAGE_NAME) {
            $errors[] = sprintf('Channel metadata package name mismatch: expected "%s", got "%s".', ReleaseArtifactPolicy::PACKAGE_NAME, $name ?? 'null');
        }

        // Verify returned version in metadata actually matches exact target
        $returnedVersions = [];
        if (is_array($metadata['versions'] ?? null)) {
            foreach ($metadata['versions'] as $ver) {
                if (is_string($ver)) {
                    $returnedVersions[] = $ver;
                }
            }
        } elseif (is_string($metadata['version'] ?? null)) {
            $returnedVersions[] = $metadata['version'];
        }

        $matchedVersion = null;
        foreach ($returnedVersions as $ver) {
            if (ltrim($ver, 'vV') === $target) {
                $matchedVersion = $ver;
                break;
            }
        }
        if ($matchedVersion === null) {
            $errors[] = sprintf(
                'Channel metadata does not confirm exact target version "%s" (observed versions: %s).',
                $target,
                $returnedVersions === [] ? 'none' : implode(', ', $returnedVersions),
            );
        }

        $dist = is_array($metadata['dist'] ?? null) ? $metadata['dist'] : null;
        $source = is_array($metadata['source'] ?? null) ? $metadata['source'] : null;

        $distType = $dist !== null && is_string($dist['type'] ?? null) ? $dist['type'] : null;
        $distUrl = $dist !== null && is_string($dist['url'] ?? null) ? $dist['url'] : null;
        $distRef = $dist !== null && is_string($dist['reference'] ?? null) ? $dist['reference'] : null;
        $sourceUrl = $source !== null && is_string($source['url'] ?? null) ? $source['url'] : null;
        $sourceRef = $source !== null && is_string($source['reference'] ?? null) ? $source['reference'] : null;

        if ($dist === null || $distType === null || $distType === '' || $distUrl === null || $distUrl === '') {
            $errors[] = 'Approved channel metadata does not expose a valid dist archive; source-only delivery is not authorized.';
        } else {
            if ($distType !== 'zip') {
                $errors[] = sprintf('Channel dist.type is "%s"; expected "zip" for Packagist/GitHub dist.', $distType);
            }
            if (!$this->isApprovedDistUrl($distUrl)) {
                $errors[] = sprintf('Channel dist.url "%s" does not match approved GitHub dist source for %s.', $distUrl, ReleaseArtifactPolicy::PACKAGE_NAME);
            }
        }

        if ($distRef === null || $distRef === '') {
            $errors[] = 'Approved channel dist metadata is missing dist.reference; fail closed.';
        } elseif ($distRef !== $qualifiedSha) {
            $errors[] = sprintf('Channel dist.reference "%s" does not match qualified SHA "%s".', $distRef, $qualifiedSha);
        }

        if ($sourceUrl !== null && $sourceUrl !== '' && !$this->isApprovedSourceUrl($sourceUrl)) {
            $errors[] = sprintf('Channel source.url "%s" does not match canonical repository URL.', $sourceUrl);
        }
        if ($sourceRef !== null && $sourceRef !== '' && $sourceRef !== $qualifiedSha) {
            $errors[] = sprintf('Channel source.reference "%s" does not match qualified SHA "%s".', $sourceRef, $qualifiedSha);
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'resolved_version' => $matchedVersion,
                'dist_exposed' => $dist !== null,
                'dist_type' => $distType,
                'dist_url' => $distUrl,
                'dist_reference' => $distRef,
                'source_url' => $sourceUrl,
                'source_reference' => $sourceRef,
            ],
        ];
    }

    /**
     * Evaluates `vendor/composer/installed.json` to prove exact version, actual
     * `installation-source === "dist"` (rejecting source fallback), approved GitHub dist
     * metadata, qualified SHA match, and reconciliation with pre-install channel metadata.
     *
     * @param array<mixed> $installedJson
     * @param array<string, mixed>|null $channelDetails
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function evaluateInstalledMetadata(
        array $installedJson,
        string $target,
        string $qualifiedSha,
        ?array $channelDetails = null,
    ): array {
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
        $sourceUrl = $source !== null && is_string($source['url'] ?? null) ? $source['url'] : null;
        $sourceRef = $source !== null && is_string($source['reference'] ?? null) ? $source['reference'] : null;

        if ($distType === null || $distType === '' || $distUrl === null || $distUrl === '' || $distRef === null || $distRef === '') {
            $errors[] = 'Installed package metadata is missing complete dist type/url/reference.';
        } else {
            if ($distType !== 'zip') {
                $errors[] = sprintf('Installed dist.type is "%s"; expected "zip".', $distType);
            }
            if (!$this->isApprovedDistUrl($distUrl)) {
                $errors[] = sprintf('Installed dist.url "%s" does not match approved GitHub dist source.', $distUrl);
            }
            if ($distRef !== $qualifiedSha) {
                $errors[] = sprintf('Installed dist.reference "%s" does not match qualified SHA "%s".', $distRef, $qualifiedSha);
            }
        }

        if ($sourceUrl !== null && $sourceUrl !== '' && !$this->isApprovedSourceUrl($sourceUrl)) {
            $errors[] = sprintf('Installed source.url "%s" does not match canonical repository URL.', $sourceUrl);
        }
        if ($sourceRef !== null && $sourceRef !== '' && $sourceRef !== $qualifiedSha) {
            $errors[] = sprintf('Installed source.reference "%s" does not match qualified SHA "%s".', $sourceRef, $qualifiedSha);
        }

        // Reconcile observed installed metadata against pre-install channel metadata
        if ($channelDetails !== null && $channelDetails !== []) {
            if (($channelDetails['dist_type'] ?? null) !== $distType) {
                $errors[] = 'Installed dist.type does not match pre-install channel metadata.';
            }
            if (($channelDetails['dist_url'] ?? null) !== $distUrl) {
                $errors[] = 'Installed dist.url does not match pre-install channel metadata.';
            }
            if (($channelDetails['dist_reference'] ?? null) !== $distRef) {
                $errors[] = 'Installed dist.reference does not match pre-install channel metadata.';
            }
            if (
                is_string($channelDetails['source_reference'] ?? null)
                && $channelDetails['source_reference'] !== ''
            ) {
                if ($sourceRef === null || $sourceRef === '') {
                    $errors[] = 'Installed package metadata omitted source.reference that was exposed in pre-install channel metadata.';
                } elseif ($channelDetails['source_reference'] !== $sourceRef) {
                    $errors[] = 'Installed source.reference does not match pre-install channel metadata.';
                }
            }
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
                'source_url' => $sourceUrl,
                'source_reference' => $sourceRef,
            ],
        ];
    }

    /**
     * Evaluates the actual installed package directory against required files,
     * prohibited governance/dev/secret classes, and exact pre-selected RAV file hashes,
     * retaining full installed content hash evidence.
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

        $releaseFacingInstalled = [];
        foreach (ReleaseArtifactPolicy::RELEASE_FACING_FILES as $rfFile) {
            $releaseFacingInstalled[$rfFile] = $actualHashes[$rfFile] ?? null;
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'installed_package_path' => $installedPackageDir,
                'installed_file_count' => count($actualHashes),
                'expected_file_count' => count($expectedFileHashes),
                'missing_file_count' => count($missingFromInstalled),
                'unexpected_file_count' => count($unexpectedInInstalled),
                'mismatched_file_count' => count($mismatchedFiles),
                'prohibited_paths_absent' => !array_any(
                    array_keys($actualHashes),
                    static fn(string $path): bool => ReleaseArtifactPolicy::prohibitedPathReason($path) !== null,
                ),
                'installed_release_facing_hashes' => $releaseFacingInstalled,
                'installed_file_hashes' => $actualHashes,
            ],
        ];
    }

    private function isApprovedDistUrl(string $url): bool
    {
        foreach (ReleaseArtifactPolicy::APPROVED_DIST_URL_PREFIXES as $prefix) {
            if (str_starts_with($url, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isApprovedSourceUrl(string $url): bool
    {
        return $url === 'https://github.com/Maatify-ltd/php-settings.git'
            || $url === 'https://github.com/Maatify-ltd/php-settings';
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
        string $leadAcceptanceRef,
        ?string $ravEvidenceSha256,
        bool $pass,
        array $errors,
        ?string $composerVersion = null,
        ?string $effectiveConfig = null,
        array $channelMetadata = [],
        array $installedMetadata = [],
        ?string $installedPackagePath = null,
        array $treeVerification = [],
    ): array {
        return [
            'evidence_kind' => 'CENTRAL_PAV',
            'package' => ReleaseArtifactPolicy::PACKAGE_NAME,
            'target' => $target,
            'qualified_sha' => $qualifiedSha,
            'approved_channel' => ReleaseArtifactPolicy::DEFAULT_CHANNEL,
            'expected_archive_representation' => self::CHANNEL_ARCHIVE_KEY,
            'lead_acceptance_ref' => $leadAcceptanceRef,
            'rav_evidence_sha256' => $ravEvidenceSha256,
            'pav_integrity_status' => $pass ? 'PASS' : 'NOT_PASS',
            'publication_state_notice' => 'PAV evaluates published-artifact distribution integrity only and does not own or redefine Publication State. Contradictory availability evidence triggers canonical Publication-State RE-VERIFY.',
            'composer_version' => $composerVersion,
            'effective_config' => $effectiveConfig,
            'channel_metadata' => $channelMetadata,
            'installed_metadata' => $installedMetadata,
            'installed_package_path' => $installedPackagePath,
            'tree_verification' => $treeVerification,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function finalizeReport(array $report, ?string $evidenceOutPath): array
    {
        $report['evidence_written'] = false;
        $report['evidence_path'] = null;
        $report['evidence_sha256'] = null;

        if ($evidenceOutPath === null || $evidenceOutPath === '') {
            return $report;
        }

        try {
            $dir = dirname($evidenceOutPath);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException(sprintf('Unable to create directory for PAV evidence output: %s', $dir));
            }

            $payload = $report;
            unset($payload['evidence_written'], $payload['evidence_path'], $payload['evidence_sha256']);
            $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($evidenceOutPath, $json . "\n") === false) {
                throw new RuntimeException(sprintf('Unable to write PAV evidence file: %s', $evidenceOutPath));
            }

            $digest = hash_file('sha256', $evidenceOutPath);
            $report['evidence_written'] = true;
            $report['evidence_path'] = $evidenceOutPath;
            $report['evidence_sha256'] = is_string($digest) ? $digest : null;
        } catch (Throwable $e) {
            $report['pav_integrity_status'] = 'NOT_PASS';
            $existingErrors = is_array($report['errors'] ?? null) ? $report['errors'] : [];
            $existingErrors[] = 'Evidence write failed: ' . $e->getMessage();
            $report['errors'] = $existingErrors;
        }

        return $report;
    }
}

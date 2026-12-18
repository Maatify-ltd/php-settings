<?php

declare(strict_types=1);

namespace Maatify\Settings\Tooling;

use RuntimeException;

require_once __DIR__ . '/ReleaseArtifactPolicy.php';

/**
 * Repository-owned mechanical Release Artifact Verification (RAV) engine
 * (CI_WORKFLOW_STANDARD 10.2.0 §§2.5, 2.5.1, 2.5.2; LIBRARY_PRESENTATION_STANDARD 7.1.0 §20.2;
 * COMPOSER_PACKAGE_STANDARD 11.0.0 §26).
 *
 * Isolates the exact candidate SHA in a fresh detached clone (never reading the caller's
 * dirty or working tree), builds both `git archive` and `composer archive` for that exact
 * SHA, verifies all mechanical `A` obligations and archive safety/byte-correspondence, and
 * emits reviewable evidence surfacing all `B` semantic obligations for Lead review without
 * claiming semantic acceptance or release qualification.
 */
final class ReleaseArtifactVerifier
{
    /**
     * Runs mechanical RAV against an exact candidate commit SHA and exact SemVer target.
     *
     * @return array<string, mixed>
     */
    public function verify(
        string $repoRoot,
        string $target,
        string $sha,
        ?string $evidenceOutPath = null,
    ): array {
        $errors = [];

        if (!ReleaseArtifactPolicy::isValidSemverTarget($target)) {
            $errors[] = sprintf('Invalid SemVer target "%s": exact SemVer version is required (e.g. 1.0.0-rc.1).', $target);
        }
        if (!ReleaseArtifactPolicy::isValidCommitSha($sha)) {
            $errors[] = sprintf('Invalid candidate SHA "%s": exact 40-character lowercase hexadecimal commit SHA is required.', $sha);
        }

        $realRepo = realpath($repoRoot);
        if ($realRepo === false || !is_dir($realRepo)) {
            $errors[] = sprintf('Repository root does not exist: %s', $repoRoot);
        }

        if ($errors !== []) {
            return $this->buildFailureReport($target, $sha, null, $errors);
        }
        assert(is_string($realRepo));

        $gitEnv = ReleaseArtifactPolicy::cleanEnvironment();

        $resolveCommit = ReleaseArtifactPolicy::runCommand(
            ['git', '-C', $realRepo, 'rev-parse', '--verify', '--quiet', $sha . '^{commit}'],
            $realRepo,
            $gitEnv,
        );
        $resolvedSha = trim($resolveCommit['stdout']);
        if ($resolveCommit['exit_code'] !== 0 || $resolvedSha !== $sha) {
            return $this->buildFailureReport(
                $target,
                $sha,
                null,
                [sprintf('Candidate SHA %s does not resolve to an exact commit object in %s.', $sha, $realRepo)],
            );
        }

        $resolveTree = ReleaseArtifactPolicy::runCommand(
            ['git', '-C', $realRepo, 'rev-parse', '--verify', '--quiet', $sha . '^{tree}'],
            $realRepo,
            $gitEnv,
        );
        $treeSha = trim($resolveTree['stdout']);
        if ($resolveTree['exit_code'] !== 0 || !ReleaseArtifactPolicy::isValidCommitSha($treeSha)) {
            return $this->buildFailureReport(
                $target,
                $sha,
                null,
                [sprintf('Unable to resolve tree SHA for candidate commit %s.', $sha)],
            );
        }

        $workDir = ReleaseArtifactPolicy::createTempDir('maatify-rav-');

        try {
            $checkoutDir = $workDir . '/checkout';
            $composerHome = $workDir . '/composer-home';
            $composerCache = $workDir . '/composer-cache';
            $gitArchivePath = $workDir . '/git-archive.tar';
            $composerArchivePath = $workDir . '/composer-archive.tar';
            $gitExtractDir = $workDir . '/git-extract';
            $composerExtractDir = $workDir . '/composer-extract';

            foreach ([$composerHome, $composerCache, $gitExtractDir, $composerExtractDir] as $dir) {
                if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw new RuntimeException(sprintf('Unable to create working directory: %s', $dir));
                }
            }

            $isolatedEnv = ReleaseArtifactPolicy::cleanEnvironment([
                'COMPOSER_HOME' => $composerHome,
                'COMPOSER_CACHE_DIR' => $composerCache,
            ]);

            // 1. Isolated candidate checkout (never mixes working tree with candidate SHA)
            $clone = ReleaseArtifactPolicy::runCommand(
                ['git', 'clone', '--quiet', '--local', '--no-checkout', $realRepo, $checkoutDir],
                $workDir,
                $isolatedEnv,
            );
            if ($clone['exit_code'] !== 0) {
                return $this->buildFailureReport($target, $sha, $treeSha, ['Isolated local clone failed: ' . trim($clone['stderr'])]);
            }

            $checkout = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'checkout', '--quiet', '--detach', $sha],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($checkout['exit_code'] !== 0) {
                return $this->buildFailureReport($target, $sha, $treeSha, ['Isolated detached checkout failed: ' . trim($checkout['stderr'])]);
            }

            $headCheck = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'rev-parse', '--verify', '--quiet', 'HEAD^{commit}'],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($headCheck['exit_code'] !== 0 || trim($headCheck['stdout']) !== $sha) {
                return $this->buildFailureReport($target, $sha, $treeSha, ['Isolated checkout HEAD does not match exact candidate SHA.']);
            }

            $statusCheck = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'status', '--porcelain', '--untracked-files=all', '--ignored=matching'],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($statusCheck['exit_code'] !== 0 || trim($statusCheck['stdout']) !== '') {
                return $this->buildFailureReport($target, $sha, $treeSha, ['Isolated candidate checkout is not clean.']);
            }

            $composerVersionCmd = ReleaseArtifactPolicy::runCommand(['composer', '--version'], $checkoutDir, $isolatedEnv);
            $composerVersion = trim($composerVersionCmd['stdout']);

            // 2. Build actual git archive and composer archive for the exact SHA
            $gitArchiveCmd = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'archive', '--format=tar', '--output=' . $gitArchivePath, $sha],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($gitArchiveCmd['exit_code'] !== 0 || !is_file($gitArchivePath)) {
                return $this->buildFailureReport($target, $sha, $treeSha, ['git archive failed: ' . trim($gitArchiveCmd['stderr'])]);
            }

            $composerArchiveCmd = ReleaseArtifactPolicy::runCommand(
                ['composer', 'archive', '--working-dir=' . $checkoutDir, '--format=tar', '--dir=' . $workDir, '--file=composer-archive', '--no-interaction'],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($composerArchiveCmd['exit_code'] !== 0 || !is_file($composerArchivePath)) {
                return $this->buildFailureReport($target, $sha, $treeSha, ['composer archive failed: ' . trim($composerArchiveCmd['stderr'] . "\n" . $composerArchiveCmd['stdout'])]);
            }

            $extractGit = ReleaseArtifactPolicy::runCommand(
                ['tar', '-xf', $gitArchivePath, '-C', $gitExtractDir],
                $workDir,
                $isolatedEnv,
            );
            if ($extractGit['exit_code'] !== 0) {
                return $this->buildFailureReport($target, $sha, $treeSha, ['Failed to extract git archive: ' . trim($extractGit['stderr'])]);
            }

            $extractComposer = ReleaseArtifactPolicy::runCommand(
                ['tar', '-xf', $composerArchivePath, '-C', $composerExtractDir],
                $workDir,
                $isolatedEnv,
            );
            if ($extractComposer['exit_code'] !== 0) {
                return $this->buildFailureReport($target, $sha, $treeSha, ['Failed to extract composer archive: ' . trim($extractComposer['stderr'])]);
            }

            // 3. Hash candidate checkout tree (excluding .git/) and both extracted archives
            $candidateHashes = $this->hashCandidateTree($checkoutDir);
            $gitArchiveFileHashes = ReleaseArtifactPolicy::hashDirectory($gitExtractDir);
            $composerArchiveFileHashes = ReleaseArtifactPolicy::hashDirectory($composerExtractDir);

            $gitArchiveSha256 = hash_file('sha256', $gitArchivePath);
            $composerArchiveSha256 = hash_file('sha256', $composerArchivePath);
            if ($gitArchiveSha256 === false || $composerArchiveSha256 === false) {
                throw new RuntimeException('Unable to compute SHA-256 hash of built archives.');
            }

            // 4. Execute mechanical A obligations (§2.5.1, §2.5.2)
            $manifestCheck = $this->checkManifest($checkoutDir, $isolatedEnv, $candidateHashes, $gitArchiveFileHashes, $composerArchiveFileHashes);
            $filesCheck = $this->checkRequiredFilesAndLinks($candidateHashes, $gitArchiveFileHashes, $composerArchiveFileHashes, $gitExtractDir, $composerExtractDir);
            $distCheck = $this->checkDistributionSafetyAndCorrespondence($candidateHashes, $gitArchiveFileHashes, $composerArchiveFileHashes);
            $changelogContent = $this->readFileOrEmpty($checkoutDir . '/CHANGELOG.md');
            $changelogCheck = $this->checkChangelogStructure($changelogContent, $target);
            $readmeContent = $this->readFileOrEmpty($checkoutDir . '/README.md');
            $readmeChecks = $this->checkReadmeMechanical($readmeContent, $target);
            $securityContent = $this->readFileOrEmpty($checkoutDir . '/SECURITY.md');
            $securityCheck = $this->checkSecurityMechanical($securityContent, $target);

            $obligations = [
                'RP-MANIFEST' => [
                    'required_components' => 'A',
                    'mechanical_status' => $manifestCheck['ok'] ? 'PASS' : 'FAIL',
                    'semantic_status' => 'NOT_REQUIRED',
                    'errors' => $manifestCheck['errors'],
                    'details' => $manifestCheck['details'],
                ],
                'RP-FILES' => [
                    'required_components' => 'A',
                    'mechanical_status' => $filesCheck['ok'] ? 'PASS' : 'FAIL',
                    'semantic_status' => 'NOT_REQUIRED',
                    'errors' => $filesCheck['errors'],
                    'details' => $filesCheck['details'],
                ],
                'RP-DIST' => [
                    'required_components' => 'A',
                    'mechanical_status' => $distCheck['ok'] ? 'PASS' : 'FAIL',
                    'semantic_status' => 'NOT_REQUIRED',
                    'errors' => $distCheck['errors'],
                    'details' => $distCheck['details'],
                ],
                'RP-CL-STRUCT' => [
                    'required_components' => 'A',
                    'mechanical_status' => $changelogCheck['ok'] ? 'PASS' : 'FAIL',
                    'semantic_status' => 'NOT_REQUIRED',
                    'errors' => $changelogCheck['errors'],
                    'details' => $changelogCheck['details'],
                ],
                'RP-ID-TARGET' => [
                    'required_components' => 'A+B',
                    'mechanical_status' => $readmeChecks['id_target']['ok'] ? 'PASS' : 'FAIL',
                    'semantic_status' => 'PENDING_LEAD_SEMANTIC_REVIEW',
                    'errors' => $readmeChecks['id_target']['errors'],
                    'details' => $readmeChecks['id_target']['details'],
                ],
                'RP-INSTALL' => [
                    'required_components' => 'A+B',
                    'mechanical_status' => $readmeChecks['install']['ok'] ? 'PASS' : 'FAIL',
                    'semantic_status' => 'PENDING_LEAD_SEMANTIC_REVIEW',
                    'errors' => $readmeChecks['install']['errors'],
                    'details' => $readmeChecks['install']['details'],
                ],
                'RP-SEC-LIFECYCLE' => [
                    'required_components' => 'A+B',
                    'mechanical_status' => $securityCheck['ok'] ? 'PASS' : 'FAIL',
                    'semantic_status' => 'PENDING_LEAD_SEMANTIC_REVIEW',
                    'errors' => $securityCheck['errors'],
                    'details' => $securityCheck['details'],
                ],
                'RP-NO-FALSE-PUB' => [
                    'required_components' => 'B',
                    'mechanical_status' => 'NOT_APPLICABLE_SEMANTIC_ONLY',
                    'semantic_status' => 'PENDING_LEAD_SEMANTIC_REVIEW',
                    'errors' => [],
                    'details' => [
                        'review_files' => ['README.md', 'CHANGELOG.md', 'SECURITY.md', 'SETTINGS_PACKAGE_REFERENCE.md'],
                        'note' => 'Lead must review raw release-facing files in context; keyword or CI checks never establish semantic acceptance.',
                    ],
                ],
                'RP-TIME-SCOPE' => [
                    'required_components' => 'B',
                    'mechanical_status' => 'NOT_APPLICABLE_SEMANTIC_ONLY',
                    'semantic_status' => 'PENDING_LEAD_SEMANTIC_REVIEW',
                    'errors' => [],
                    'details' => [
                        'review_files' => ['README.md', 'SETTINGS_PACKAGE_REFERENCE.md', 'SECURITY.md'],
                        'note' => 'Lead must verify that all static publication-state statements are time-scoped to qualification.',
                    ],
                ],
                'RP-CL-SEMANTIC' => [
                    'required_components' => 'B',
                    'mechanical_status' => 'NOT_APPLICABLE_SEMANTIC_ONLY',
                    'semantic_status' => 'PENDING_LEAD_SEMANTIC_REVIEW',
                    'errors' => [],
                    'details' => [
                        'review_files' => ['CHANGELOG.md'],
                        'note' => 'Lead must review allocation, [Unreleased] boundary, and full document meaning.',
                    ],
                ],
            ];

            $allErrors = [];
            foreach ($obligations as $id => $obligation) {
                foreach ($obligation['errors'] as $err) {
                    $allErrors[] = sprintf('[%s] %s', $id, $err);
                }
            }

            $releaseFacingHashes = [];
            foreach (ReleaseArtifactPolicy::RELEASE_FACING_FILES as $file) {
                $releaseFacingHashes[$file] = [
                    'candidate_sha256' => $candidateHashes[$file] ?? null,
                    'git_archive_sha256' => $gitArchiveFileHashes[$file] ?? null,
                    'composer_archive_sha256' => $composerArchiveFileHashes[$file] ?? null,
                ];
            }

            $mechanicalPass = $allErrors === [];

            $report = [
                'evidence_kind' => 'CENTRAL_RAV_MECHANICAL',
                'package' => ReleaseArtifactPolicy::PACKAGE_NAME,
                'target' => $target,
                'candidate_sha' => $sha,
                'candidate_tree_sha' => $treeSha,
                'composer_version' => $composerVersion,
                'mechanical_status' => $mechanicalPass ? 'PASS' : 'FAIL',
                'qualification_status' => 'NOT_QUALIFIED_BY_MECHANICAL_RUN_ALONE',
                'lead_semantic_review_notice' => 'Mechanical RAV establishes deterministic A facts and archive integrity only. Lead semantic review of B components and independent Owner Release Authorization remain required before qualification or publication.',
                'obligations' => $obligations,
                'release_facing_hashes' => $releaseFacingHashes,
                'archives' => [
                    'git' => [
                        'format' => 'tar',
                        'archive_sha256' => $gitArchiveSha256,
                        'file_count' => count($gitArchiveFileHashes),
                        'file_hashes' => $gitArchiveFileHashes,
                    ],
                    'composer' => [
                        'format' => 'tar',
                        'archive_sha256' => $composerArchiveSha256,
                        'file_count' => count($composerArchiveFileHashes),
                        'file_hashes' => $composerArchiveFileHashes,
                    ],
                    'archives_byte_equivalent' => $gitArchiveFileHashes === $composerArchiveFileHashes,
                ],
                'errors' => $allErrors,
            ];

            if ($evidenceOutPath !== null && $evidenceOutPath !== '') {
                $this->writeEvidenceFile($evidenceOutPath, $report);
            }

            return $report;
        } finally {
            ReleaseArtifactPolicy::removeDirectory($workDir);
        }
    }

    /**
     * Mechanical `RP-CL-STRUCT` check: exact undated target heading exists, is unique,
     * has no date, and appears as the first release section (after optional [Unreleased]).
     *
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function checkChangelogStructure(string $content, string $target): array
    {
        $errors = [];
        $exactHeading = sprintf('## [%s]', $target);
        $escapedTarget = preg_quote($target, '/');

        $undatedMatches = preg_match_all('/^## \[' . $escapedTarget . '\]$/m', $content);
        $datedMatches = preg_match_all('/^## \[' . $escapedTarget . '\]\s*-\s*.+$/m', $content);

        if ($undatedMatches === false || $datedMatches === false) {
            return ['ok' => false, 'errors' => ['Failed to parse CHANGELOG.md headings.'], 'details' => []];
        }

        if ($datedMatches > 0) {
            $errors[] = sprintf('CHANGELOG.md assigns a premature date to target section %s.', $exactHeading);
        }
        if ($undatedMatches === 0) {
            $errors[] = sprintf('CHANGELOG.md is missing the exact undated target section %s.', $exactHeading);
        } elseif ($undatedMatches > 1) {
            $errors[] = sprintf('CHANGELOG.md contains duplicate target sections for %s (%d occurrences).', $exactHeading, $undatedMatches);
        }

        // Check position: first non-[Unreleased] H2 release section must be `## [<target>]`.
        preg_match_all('/^## \[([^\]]+)\](.*)$/m', $content, $sectionMatches, PREG_SET_ORDER);
        $releaseSections = [];
        foreach ($sectionMatches as $match) {
            $label = $match[1];
            if (strtolower($label) === 'unreleased') {
                continue;
            }
            $releaseSections[] = trim($match[0]);
        }

        $firstReleaseSection = $releaseSections[0] ?? null;
        if ($firstReleaseSection !== $exactHeading) {
            $errors[] = sprintf(
                'Expected first release section in CHANGELOG.md to be "%s", found %s.',
                $exactHeading,
                $firstReleaseSection === null ? 'none' : '"' . $firstReleaseSection . '"',
            );
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'expected_heading' => $exactHeading,
                'undated_occurrences' => $undatedMatches,
                'dated_occurrences' => $datedMatches,
                'first_release_section' => $firstReleaseSection,
            ],
        ];
    }

    /**
     * Mechanical A checks for `RP-ID-TARGET` and `RP-INSTALL` in README.md.
     *
     * @return array{
     *     id_target: array{ok: bool, errors: list<string>, details: array<string, mixed>},
     *     install: array{ok: bool, errors: list<string>, details: array<string, mixed>}
     * }
     */
    public function checkReadmeMechanical(string $content, string $target): array
    {
        $idErrors = [];
        if ($content === '') {
            $idErrors[] = 'README.md is empty or missing.';
        } elseif (!str_contains($content, $target)) {
            $idErrors[] = sprintf('README.md does not mention exact release target "%s".', $target);
        }

        $installErrors = [];
        $expectedCommand = sprintf('composer require %s:%s', ReleaseArtifactPolicy::PACKAGE_NAME, $target);
        if (!str_contains($content, $expectedCommand)) {
            $installErrors[] = sprintf('README.md is missing the exact target install command "%s".', $expectedCommand);
        }

        // Reject unqualified generic install command `composer require maatify/php-settings`
        // (i.e. not followed by `:<exact-target>`).
        $escapedPkg = preg_quote(ReleaseArtifactPolicy::PACKAGE_NAME, '/');
        if (preg_match_all('/composer\s+require\s+' . $escapedPkg . '(?::([^\s`"\']+))?/', $content, $cmdMatches, PREG_SET_ORDER) !== false) {
            foreach ($cmdMatches as $match) {
                $constraint = $match[1] ?? null;
                if ($constraint !== $target) {
                    $installErrors[] = sprintf(
                        'README.md contains non-exact install command "%s" (expected exact target "%s").',
                        $match[0],
                        $expectedCommand,
                    );
                }
            }
        }

        $installSection = $this->extractMarkdownSection($content, '## Installation');

        return [
            'id_target' => [
                'ok' => $idErrors === [],
                'errors' => $idErrors,
                'details' => [
                    'target_present' => str_contains($content, $target),
                ],
            ],
            'install' => [
                'ok' => $installErrors === [],
                'errors' => $installErrors,
                'details' => [
                    'expected_command' => $expectedCommand,
                    'installation_section_excerpt' => $installSection,
                ],
            ],
        ];
    }

    /**
     * Mechanical A check for `RP-SEC-LIFECYCLE` in SECURITY.md.
     *
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function checkSecurityMechanical(string $content, string $target): array
    {
        $errors = [];
        if ($content === '') {
            $errors[] = 'SECURITY.md is empty or missing.';
        }

        $hasSupportedHeading = preg_match('/^## Supported [Vv]ersions$/m', $content) === 1;
        if (!$hasSupportedHeading) {
            $errors[] = 'SECURITY.md is missing a "## Supported versions" section.';
        }

        if (ReleaseArtifactPolicy::isPrereleaseTarget($target)) {
            if (!str_contains($content, $target)) {
                $errors[] = sprintf('SECURITY.md does not label the release artifact lifecycle identity "%s".', $target);
            }
            if (stripos($content, 'actively supported release line') !== false) {
                $errors[] = 'SECURITY.md claims an actively supported release line for a pre-release target without an established Stable line.';
            }
        }

        $supportedSection = $this->extractMarkdownSection($content, '## Supported versions')
            ?? $this->extractMarkdownSection($content, '## Supported Versions');

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'supported_versions_section' => $supportedSection,
            ],
        ];
    }

    /**
     * Checks that retained local relative Markdown links inside an extracted archive
     * do not break due to archive exclusions (COMPOSER_PACKAGE_STANDARD §26).
     *
     * @param array<string, string> $archiveFileHashes
     * @return list<string>
     */
    public function checkRetainedDocLinks(array $archiveFileHashes, string $extractDir): array
    {
        $errors = [];
        foreach (array_keys($archiveFileHashes) as $relativePath) {
            if (!str_ends_with($relativePath, '.md') && $relativePath !== 'llms.txt') {
                continue;
            }
            $fullPath = $extractDir . '/' . $relativePath;
            $content = @file_get_contents($fullPath);
            if (!is_string($content)) {
                continue;
            }

            if (preg_match_all('/\]\(([^)\s]+)\)/', $content, $matches) === false) {
                continue;
            }
            foreach ($matches[1] as $link) {
                if (preg_match('/^(https?:|mailto:|#)/', $link) === 1) {
                    continue;
                }
                $targetPath = explode('#', $link, 2)[0];
                if ($targetPath === '') {
                    continue;
                }

                $baseDir = dirname($fullPath);
                $resolved = realpath($baseDir . '/' . $targetPath);
                $realExtract = realpath($extractDir);
                if (
                    $resolved === false
                    || $realExtract === false
                    || (!str_starts_with($resolved, $realExtract . DIRECTORY_SEPARATOR) && $resolved !== $realExtract)
                ) {
                    $errors[] = sprintf('Broken relative link in retained archive file %s -> %s', $relativePath, $link);
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $candidateHashes
     * @param array<string, string> $gitArchiveHashes
     * @param array<string, string> $composerArchiveHashes
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    private function checkManifest(
        string $checkoutDir,
        array $env,
        array $candidateHashes,
        array $gitArchiveHashes,
        array $composerArchiveHashes,
    ): array {
        $errors = [];
        $composerPath = $checkoutDir . '/composer.json';
        $raw = @file_get_contents($composerPath);
        if (!is_string($raw)) {
            return ['ok' => false, 'errors' => ['composer.json is missing from candidate checkout.'], 'details' => []];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'errors' => ['composer.json is not valid JSON.'], 'details' => []];
        }

        if (($decoded['name'] ?? null) !== ReleaseArtifactPolicy::PACKAGE_NAME) {
            $errors[] = sprintf('composer.json name must be "%s".', ReleaseArtifactPolicy::PACKAGE_NAME);
        }
        if (($decoded['type'] ?? null) !== 'library') {
            $errors[] = 'composer.json type must be "library".';
        }
        if (($decoded['license'] ?? null) !== 'proprietary') {
            $errors[] = 'composer.json license must be "proprietary".';
        }
        if (array_key_exists('version', $decoded)) {
            $errors[] = 'composer.json must not commit a "version" field.';
        }
        if (($decoded['minimum-stability'] ?? null) !== 'stable') {
            $errors[] = 'composer.json minimum-stability must be "stable".';
        }
        if (($decoded['prefer-stable'] ?? null) !== true) {
            $errors[] = 'composer.json prefer-stable must be true.';
        }

        foreach (['candidate' => $candidateHashes, 'git_archive' => $gitArchiveHashes, 'composer_archive' => $composerArchiveHashes] as $label => $files) {
            if (array_key_exists('composer.lock', $files)) {
                $errors[] = sprintf('composer.lock must not be present in %s.', $label);
            }
        }

        $validate = ReleaseArtifactPolicy::runCommand(
            ['composer', 'validate', '--strict', '--no-interaction'],
            $checkoutDir,
            $env,
        );
        if ($validate['exit_code'] !== 0) {
            $errors[] = 'composer validate --strict failed in isolated candidate checkout: ' . trim($validate['stderr'] . ' ' . $validate['stdout']);
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'name' => $decoded['name'] ?? null,
                'type' => $decoded['type'] ?? null,
                'license' => $decoded['license'] ?? null,
                'composer_validate_strict' => $validate['exit_code'] === 0 ? 'PASS' : 'FAIL',
            ],
        ];
    }

    /**
     * @param array<string, string> $candidateHashes
     * @param array<string, string> $gitArchiveHashes
     * @param array<string, string> $composerArchiveHashes
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    private function checkRequiredFilesAndLinks(
        array $candidateHashes,
        array $gitArchiveHashes,
        array $composerArchiveHashes,
        string $gitExtractDir,
        string $composerExtractDir,
    ): array {
        $errors = [];

        $required = ReleaseArtifactPolicy::REQUIRED_FILES;
        foreach (array_keys($candidateHashes) as $path) {
            if (str_starts_with($path, 'src/') || str_starts_with($path, 'examples/')) {
                $required[] = $path;
            }
        }
        $required = array_values(array_unique($required));
        sort($required, SORT_STRING);

        foreach (['candidate' => $candidateHashes, 'git_archive' => $gitArchiveHashes, 'composer_archive' => $composerArchiveHashes] as $label => $hashes) {
            foreach ($required as $req) {
                if (!array_key_exists($req, $hashes)) {
                    $errors[] = sprintf('Required file "%s" is missing from %s.', $req, $label);
                }
            }
        }

        foreach ($this->checkRetainedDocLinks($gitArchiveHashes, $gitExtractDir) as $linkErr) {
            $errors[] = '[git_archive] ' . $linkErr;
        }
        foreach ($this->checkRetainedDocLinks($composerArchiveHashes, $composerExtractDir) as $linkErr) {
            $errors[] = '[composer_archive] ' . $linkErr;
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'required_file_count' => count($required),
                'checked_archives' => ['git', 'composer'],
            ],
        ];
    }

    /**
     * @param array<string, string> $candidateHashes
     * @param array<string, string> $gitArchiveHashes
     * @param array<string, string> $composerArchiveHashes
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    private function checkDistributionSafetyAndCorrespondence(
        array $candidateHashes,
        array $gitArchiveHashes,
        array $composerArchiveHashes,
    ): array {
        $errors = [];

        foreach (['git_archive' => $gitArchiveHashes, 'composer_archive' => $composerArchiveHashes] as $label => $archiveHashes) {
            if ($archiveHashes === []) {
                $errors[] = sprintf('%s is empty.', $label);
                continue;
            }
            foreach ($archiveHashes as $path => $digest) {
                $prohibited = ReleaseArtifactPolicy::prohibitedPathReason($path);
                if ($prohibited !== null) {
                    $errors[] = sprintf('%s contains prohibited path "%s" (%s).', $label, $path, $prohibited);
                }
                if (!array_key_exists($path, $candidateHashes)) {
                    $errors[] = sprintf('%s contains unexpected path "%s" not present in candidate SHA tree.', $label, $path);
                } elseif ($candidateHashes[$path] !== $digest) {
                    $errors[] = sprintf('%s file "%s" SHA-256 differs from candidate SHA tree.', $label, $path);
                }
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'git_archive_file_count' => count($gitArchiveHashes),
                'composer_archive_file_count' => count($composerArchiveHashes),
                'archives_byte_equivalent' => $gitArchiveHashes === $composerArchiveHashes,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function hashCandidateTree(string $checkoutDir): array
    {
        $all = ReleaseArtifactPolicy::hashDirectory($checkoutDir);
        $filtered = [];
        foreach ($all as $path => $hash) {
            if ($path === '.git' || str_starts_with($path, '.git/')) {
                continue;
            }
            $filtered[$path] = $hash;
        }

        return $filtered;
    }

    private function readFileOrEmpty(string $path): string
    {
        $content = @file_get_contents($path);

        return is_string($content) ? $content : '';
    }

    private function extractMarkdownSection(string $markdown, string $heading): ?string
    {
        $pattern = '/^' . preg_quote($heading, '/') . '\R(.*?)(?=^## |\z)/ms';
        if (preg_match($pattern, $markdown, $match) !== 1) {
            return null;
        }

        return trim($match[1]);
    }

    /**
     * @param list<string> $errors
     * @return array<string, mixed>
     */
    private function buildFailureReport(string $target, string $sha, ?string $treeSha, array $errors): array
    {
        return [
            'evidence_kind' => 'CENTRAL_RAV_MECHANICAL',
            'package' => ReleaseArtifactPolicy::PACKAGE_NAME,
            'target' => $target,
            'candidate_sha' => $sha,
            'candidate_tree_sha' => $treeSha,
            'mechanical_status' => 'FAIL',
            'qualification_status' => 'NOT_QUALIFIED',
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
            throw new RuntimeException(sprintf('Unable to create directory for evidence output: %s', $dir));
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException(sprintf('Unable to write evidence file: %s', $path));
        }
    }
}

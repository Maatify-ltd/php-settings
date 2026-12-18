<?php

declare(strict_types=1);

namespace Maatify\Settings\Tooling;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/ReleaseArtifactPolicy.php';

/**
 * Repository-owned mechanical Release Artifact Verification (RAV) engine
 * (CI_WORKFLOW_STANDARD 10.2.0 §§2.5, 2.5.1, 2.5.2; LIBRARY_PRESENTATION_STANDARD 7.1.0 §20.2;
 * COMPOSER_PACKAGE_STANDARD 11.0.0 §26).
 *
 * Isolates the exact candidate SHA in a fresh detached clone (never reading the caller's
 * dirty or working tree), proves every file in the isolated checkout matches the exact Git
 * blobs of that SHA, verifies engine identity when the candidate tree contains this verifier,
 * builds both `git archive` and `composer archive` for that exact SHA, verifies all mechanical
 * `A` obligations and archive safety/byte-correspondence, and emits reviewable evidence
 * surfacing all `B` semantic obligations for Lead review without claiming semantic acceptance
 * or release qualification.
 */
final class ReleaseArtifactVerifier
{
    /**
     * Repository-relative paths of the verifier engine files whose SHA-256 identity
     * is bound to the evidence and reconciled with the candidate SHA when present.
     *
     * @var list<string>
     */
    private const ENGINE_FILES = [
        'scripts/verify-release-artifact.php',
        'scripts/lib/ReleaseArtifactPolicy.php',
        'scripts/lib/ReleaseArtifactVerifier.php',
    ];

    /**
     * Runs mechanical RAV against an exact candidate commit SHA and exact SemVer target.
     *
     * Always writes the evidence report to $evidenceOutPath when provided (including on
     * early failure) so a stale PASS file from a previous run can never be mistaken for
     * evidence of a failed invocation.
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
            return $this->finalizeReport($this->buildFailureReport($target, $sha, null, $errors), $evidenceOutPath);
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
            return $this->finalizeReport(
                $this->buildFailureReport(
                    $target,
                    $sha,
                    null,
                    [sprintf('Candidate SHA %s does not resolve to an exact commit object in %s.', $sha, $realRepo)],
                ),
                $evidenceOutPath,
            );
        }

        $resolveTree = ReleaseArtifactPolicy::runCommand(
            ['git', '-C', $realRepo, 'rev-parse', '--verify', '--quiet', $sha . '^{tree}'],
            $realRepo,
            $gitEnv,
        );
        $treeSha = trim($resolveTree['stdout']);
        if ($resolveTree['exit_code'] !== 0 || !ReleaseArtifactPolicy::isValidCommitSha($treeSha)) {
            return $this->finalizeReport(
                $this->buildFailureReport(
                    $target,
                    $sha,
                    null,
                    [sprintf('Unable to resolve tree SHA for candidate commit %s.', $sha)],
                ),
                $evidenceOutPath,
            );
        }

        $workDir = null;

        try {
            $workDir = ReleaseArtifactPolicy::createTempDir('maatify-rav-');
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
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['Isolated local clone failed: ' . trim($clone['stderr'])]),
                    $evidenceOutPath,
                );
            }

            $checkout = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'checkout', '--quiet', '--detach', $sha],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($checkout['exit_code'] !== 0) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['Isolated detached checkout failed: ' . trim($checkout['stderr'])]),
                    $evidenceOutPath,
                );
            }

            $headCheck = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'rev-parse', '--verify', '--quiet', 'HEAD^{commit}'],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($headCheck['exit_code'] !== 0 || trim($headCheck['stdout']) !== $sha) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['Isolated checkout HEAD does not match exact candidate SHA.']),
                    $evidenceOutPath,
                );
            }

            $statusCheck = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'status', '--porcelain', '--untracked-files=all', '--ignored=matching'],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($statusCheck['exit_code'] !== 0 || trim($statusCheck['stdout']) !== '') {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['Isolated candidate checkout is not clean.']),
                    $evidenceOutPath,
                );
            }

            // 2. Prove every file in the isolated checkout matches the exact Git blobs of $sha
            $candidateHashes = $this->hashCandidateTree($checkoutDir);
            $blobErrors = $this->verifyCheckoutMatchesGitBlobs($checkoutDir, $sha, $isolatedEnv, $candidateHashes);
            if ($blobErrors !== []) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, $blobErrors),
                    $evidenceOutPath,
                );
            }

            // 3. Record running engine identity and enforce exact match when candidate contains this engine
            $engineInfo = $this->verifyEngineIdentity($candidateHashes);
            if ($engineInfo['errors'] !== []) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, $engineInfo['errors']),
                    $evidenceOutPath,
                );
            }

            $composerVersionCmd = ReleaseArtifactPolicy::runCommand(['composer', '--version'], $checkoutDir, $isolatedEnv);
            if ($composerVersionCmd['exit_code'] !== 0 || trim($composerVersionCmd['stdout']) === '') {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['Unable to determine Composer version: ' . trim($composerVersionCmd['stderr'])]),
                    $evidenceOutPath,
                );
            }
            $composerVersion = trim($composerVersionCmd['stdout']);

            // 4. Build actual git archive and composer archive for the exact SHA
            $gitArchiveCmd = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'archive', '--format=tar', '--output=' . $gitArchivePath, $sha],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($gitArchiveCmd['exit_code'] !== 0 || !is_file($gitArchivePath)) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['git archive failed: ' . trim($gitArchiveCmd['stderr'])]),
                    $evidenceOutPath,
                );
            }

            $composerArchiveCmd = ReleaseArtifactPolicy::runCommand(
                ['composer', 'archive', '--working-dir=' . $checkoutDir, '--format=tar', '--dir=' . $workDir, '--file=composer-archive', '--no-interaction'],
                $checkoutDir,
                $isolatedEnv,
            );
            if ($composerArchiveCmd['exit_code'] !== 0 || !is_file($composerArchivePath)) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['composer archive failed: ' . trim($composerArchiveCmd['stderr'] . "\n" . $composerArchiveCmd['stdout'])]),
                    $evidenceOutPath,
                );
            }

            $extractGit = ReleaseArtifactPolicy::runCommand(
                ['tar', '-xf', $gitArchivePath, '-C', $gitExtractDir],
                $workDir,
                $isolatedEnv,
            );
            if ($extractGit['exit_code'] !== 0) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['Failed to extract git archive: ' . trim($extractGit['stderr'])]),
                    $evidenceOutPath,
                );
            }

            $extractComposer = ReleaseArtifactPolicy::runCommand(
                ['tar', '-xf', $composerArchivePath, '-C', $composerExtractDir],
                $workDir,
                $isolatedEnv,
            );
            if ($extractComposer['exit_code'] !== 0) {
                return $this->finalizeReport(
                    $this->buildFailureReport($target, $sha, $treeSha, ['Failed to extract composer archive: ' . trim($extractComposer['stderr'])]),
                    $evidenceOutPath,
                );
            }

            // 5. Hash both extracted archives
            $gitArchiveFileHashes = ReleaseArtifactPolicy::hashDirectory($gitExtractDir);
            $composerArchiveFileHashes = ReleaseArtifactPolicy::hashDirectory($composerExtractDir);

            $gitArchiveSha256 = hash_file('sha256', $gitArchivePath);
            $composerArchiveSha256 = hash_file('sha256', $composerArchivePath);
            if ($gitArchiveSha256 === false || $composerArchiveSha256 === false) {
                throw new RuntimeException('Unable to compute SHA-256 hash of built archives.');
            }

            // 6. Execute mechanical A obligations (§2.5.1, §2.5.2)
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
                'candidate_blobs_verified' => true,
                'verifier_engine' => $engineInfo['details'],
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

            return $this->finalizeReport($report, $evidenceOutPath);
        } catch (Throwable $e) {
            return $this->finalizeReport(
                $this->buildFailureReport(
                    $target,
                    $sha,
                    $treeSha,
                    ['Unexpected RAV verification exception: ' . $e->getMessage()],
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
     * Mechanical `RP-CL-STRUCT` check: exact undated target heading exists outside
     * fenced code blocks, is unique, has no date, and appears as the first release
     * section (after optional [Unreleased]).
     *
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function checkChangelogStructure(string $content, string $target): array
    {
        $errors = [];
        $exactHeading = sprintf('## [%s]', $target);
        $escapedTarget = preg_quote($target, '/');

        $outsideFences = $this->stripFencedCodeBlocks($content);

        $undatedMatches = preg_match_all('/^## \[' . $escapedTarget . '\]$/m', $outsideFences);
        $datedMatches = preg_match_all('/^## \[' . $escapedTarget . '\]\s*-\s*.+$/m', $outsideFences);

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

        // Check position: first non-[Unreleased] H2 release section outside fences must be `## [<target>]`.
        preg_match_all('/^## \[([^\]]+)\](.*)$/m', $outsideFences, $sectionMatches, PREG_SET_ORDER);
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
     * Establishes deterministic presence of the exact target and exact install command,
     * rejects unqualified generic `composer require maatify/php-settings` without a version
     * target, and surfaces all install commands and the `## Installation` section to Lead B
     * review (without regex-banning permitted time-scoped historical commands under §8.1.2).
     *
     * @return array{
     *     id_target: array{ok: bool, errors: list<string>, details: array<string, mixed>},
     *     install: array{ok: bool, errors: list<string>, details: array<string, mixed>}
     * }
     */
    public function checkReadmeMechanical(string $content, string $target): array
    {
        $idErrors = [];
        $targetPresent = $content !== '' && $this->containsExactTargetToken($content, $target);
        if ($content === '') {
            $idErrors[] = 'README.md is empty or missing.';
        } elseif (!$targetPresent) {
            $idErrors[] = sprintf('README.md does not contain exact release target token "%s".', $target);
        }

        $installSection = $this->extractMarkdownSection($content, '## Installation');
        $installErrors = [];
        $expectedCommand = sprintf('composer require %s:%s', ReleaseArtifactPolicy::PACKAGE_NAME, $target);
        $escapedPkg = preg_quote(ReleaseArtifactPolicy::PACKAGE_NAME, '/');
        $commandPattern = '/composer\s+require\s+' . $escapedPkg . '(?::([^\s`"\']+))?/';

        if ($installSection === null) {
            $installErrors[] = 'README.md is missing the "## Installation" section.';
        } else {
            $exactCommandFound = false;
            if (preg_match_all($commandPattern, $installSection, $sectionMatches, PREG_SET_ORDER) !== false) {
                foreach ($sectionMatches as $match) {
                    if (($match[1] ?? null) === $target) {
                        $exactCommandFound = true;
                        break;
                    }
                }
            }
            if (!$exactCommandFound) {
                $installErrors[] = sprintf('README.md "## Installation" section is missing the exact target install command "%s".', $expectedCommand);
            }
        }

        // Collect all `composer require maatify/php-settings...` occurrences for review;
        // fail mechanically only on an unqualified bare install command (no `:version`).
        $observedCommands = [];
        if (preg_match_all($commandPattern, $content, $cmdMatches, PREG_SET_ORDER) !== false) {
            foreach ($cmdMatches as $match) {
                $observedCommands[] = $match[0];
                $constraint = $match[1] ?? null;
                if ($constraint === null || $constraint === '') {
                    $installErrors[] = sprintf(
                        'README.md contains unqualified generic install command "%s" (exact target "%s" is required).',
                        $match[0],
                        $expectedCommand,
                    );
                }
            }
        }

        return [
            'id_target' => [
                'ok' => $idErrors === [],
                'errors' => $idErrors,
                'details' => [
                    'target_present' => $targetPresent,
                ],
            ],
            'install' => [
                'ok' => $installErrors === [],
                'errors' => $installErrors,
                'details' => [
                    'expected_command' => $expectedCommand,
                    'observed_install_commands' => $observedCommands,
                    'installation_section_excerpt' => $installSection,
                ],
            ],
        ];
    }

    /**
     * Mechanical A check for `RP-SEC-LIFECYCLE` in SECURITY.md.
     *
     * Verifies presence of `## Supported versions` and the exact artifact lifecycle target
     * token; leaves semantic judgment of support-line wording (including whether an
     * existing Stable line or negation is stated) to Lead B review.
     *
     * @return array{ok: bool, errors: list<string>, details: array<string, mixed>}
     */
    public function checkSecurityMechanical(string $content, string $target): array
    {
        $errors = [];
        if ($content === '') {
            $errors[] = 'SECURITY.md is empty or missing.';
        }

        $supportedSection = $this->extractMarkdownSection($content, '## Supported versions')
            ?? $this->extractMarkdownSection($content, '## Supported Versions');
        $targetPresent = $supportedSection !== null && $this->containsExactTargetToken($supportedSection, $target);
        if ($supportedSection === null) {
            $errors[] = 'SECURITY.md is missing a "## Supported versions" section.';
        } elseif (!$targetPresent) {
            $errors[] = sprintf('SECURITY.md "## Supported versions" section does not contain exact release artifact lifecycle target "%s".', $target);
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'details' => [
                'target_present_in_supported_versions' => $targetPresent,
                'supported_versions_section' => $supportedSection,
            ],
        ];
    }

    /**
     * Checks whether $target appears as an exact SemVer token (never matching a prefix
     * such as `1.0.0-rc.10` or `1.0.0-rc.1.1` when checking for `1.0.0-rc.1`).
     */
    private function containsExactTargetToken(string $text, string $target): bool
    {
        $pattern = '/(?<![0-9A-Za-z._+-])' . preg_quote($target, '/') . '(?![0-9A-Za-z+-]|\.[0-9A-Za-z-])/';

        return preg_match($pattern, $text) === 1;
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

            $outsideFences = $this->stripFencedCodeBlocks($content);
            if (preg_match_all('/\]\(([^)\s]+)\)/', $outsideFences, $matches) === false) {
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
     * Verifies that every file in the isolated checkout matches the exact Git blobs and
     * executable modes recorded by `git ls-tree -r -z <sha>` with no extra/missing files.
     *
     * @param array<string, string> $env
     * @param array<string, string> $candidateHashes
     * @return list<string>
     */
    private function verifyCheckoutMatchesGitBlobs(
        string $checkoutDir,
        string $sha,
        array $env,
        array $candidateHashes,
    ): array {
        $errors = [];
        $lsTree = ReleaseArtifactPolicy::runCommand(
            ['git', '-C', $checkoutDir, 'ls-tree', '-r', '-z', $sha],
            $checkoutDir,
            $env,
        );
        if ($lsTree['exit_code'] !== 0) {
            return ['Failed to enumerate candidate Git tree blobs via git ls-tree: ' . trim($lsTree['stderr'])];
        }

        $treePaths = [];
        $entries = explode("\0", $lsTree['stdout']);
        foreach ($entries as $entry) {
            if ($entry === '') {
                continue;
            }
            $tabPos = strpos($entry, "\t");
            if ($tabPos === false) {
                $errors[] = 'Malformed git ls-tree entry.';
                continue;
            }
            $meta = substr($entry, 0, $tabPos);
            $path = substr($entry, $tabPos + 1);
            $metaParts = preg_split('/\s+/', $meta);
            if (!is_array($metaParts) || count($metaParts) < 3) {
                $errors[] = sprintf('Malformed git ls-tree metadata for "%s".', $path);
                continue;
            }
            $mode = $metaParts[0];
            $expectedBlob = $metaParts[2];
            $treePaths[$path] = true;

            $fullPath = $checkoutDir . '/' . $path;
            if (!is_file($fullPath) || is_link($fullPath)) {
                $errors[] = sprintf('Candidate checkout entry "%s" is missing or is a symlink.', $path);
                continue;
            }

            $hashObj = ReleaseArtifactPolicy::runCommand(
                ['git', '-C', $checkoutDir, 'hash-object', '--no-filters', '--', $path],
                $checkoutDir,
                $env,
            );
            if ($hashObj['exit_code'] !== 0 || trim($hashObj['stdout']) !== $expectedBlob) {
                $errors[] = sprintf('Candidate checkout file "%s" does not match Git blob %s.', $path, $expectedBlob);
            }

            if ($mode === '100644' && is_executable($fullPath)) {
                $errors[] = sprintf('Candidate checkout file "%s" is executable despite mode 100644.', $path);
            } elseif ($mode === '100755' && !is_executable($fullPath)) {
                $errors[] = sprintf('Candidate checkout file "%s" is not executable despite mode 100755.', $path);
            } elseif ($mode !== '100644' && $mode !== '100755') {
                $errors[] = sprintf('Unsupported Git tree mode "%s" for "%s".', $mode, $path);
            }
        }

        foreach (array_keys($candidateHashes) as $checkedOutPath) {
            if (!isset($treePaths[$checkedOutPath])) {
                $errors[] = sprintf('Isolated candidate checkout contains unexpected file "%s" not in Git tree.', $checkedOutPath);
            }
        }

        return $errors;
    }

    /**
     * Records the exact SHA-256 identity of the running verifier engine and verifies it
     * matches the candidate SHA's own verifier files whenever the candidate tree contains them.
     *
     * @param array<string, string> $candidateHashes
     * @return array{errors: list<string>, details: array<string, mixed>}
     */
    private function verifyEngineIdentity(array $candidateHashes): array
    {
        $engineRoot = dirname(__DIR__, 2);
        $runningHashes = [];
        $errors = [];
        $candidateContainsEngine = false;

        foreach (self::ENGINE_FILES as $rel) {
            $full = $engineRoot . '/' . $rel;
            $digest = is_file($full) ? hash_file('sha256', $full) : false;
            $runningHashes[$rel] = is_string($digest) ? $digest : null;

            if (array_key_exists($rel, $candidateHashes)) {
                $candidateContainsEngine = true;
                if (!is_string($digest) || $candidateHashes[$rel] !== $digest) {
                    $errors[] = sprintf(
                        'Running RAV engine file "%s" does not match the exact blob in candidate SHA (run the verifier from the exact candidate checkout).',
                        $rel,
                    );
                }
            }
        }

        return [
            'errors' => $errors,
            'details' => [
                'files_sha256' => $runningHashes,
                'candidate_contains_engine' => $candidateContainsEngine,
                'engine_matches_candidate_sha' => $candidateContainsEngine ? $errors === [] : null,
            ],
        ];
    }

    /**
     * Strips CommonMark fenced code blocks (``` or ~~~) while preserving line structure
     * outside fences so headings/links inside examples are never mistaken for document structure.
     */
    private function stripFencedCodeBlocks(string $markdown): string
    {
        $lines = preg_split('/\R/', $markdown);
        if (!is_array($lines)) {
            return $markdown;
        }

        $result = [];
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;

        foreach ($lines as $line) {
            if (!$inFence) {
                if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m) === 1) {
                    $inFence = true;
                    $fenceChar = $m[1][0];
                    $fenceLen = strlen($m[1]);
                    continue;
                }
                $result[] = $line;
            } else {
                $escapedChar = preg_quote($fenceChar, '/');
                if (preg_match('/^ {0,3}' . $escapedChar . '{' . $fenceLen . ',}\s*$/', $line) === 1) {
                    $inFence = false;
                    $fenceChar = '';
                    $fenceLen = 0;
                }
            }
        }

        return implode("\n", $result);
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
     * Writes the report to $evidenceOutPath on EVERY outcome (including early failures)
     * so stale PASS evidence is always overwritten, and records exact write status/SHA-256.
     *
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
                throw new RuntimeException(sprintf('Unable to create directory for evidence output: %s', $dir));
            }

            $payload = $report;
            unset($payload['evidence_written'], $payload['evidence_path'], $payload['evidence_sha256']);
            $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($evidenceOutPath, $json . "\n") === false) {
                throw new RuntimeException(sprintf('Unable to write evidence file: %s', $evidenceOutPath));
            }

            $digest = hash_file('sha256', $evidenceOutPath);
            $report['evidence_written'] = true;
            $report['evidence_path'] = $evidenceOutPath;
            $report['evidence_sha256'] = is_string($digest) ? $digest : null;
        } catch (Throwable $e) {
            $report['mechanical_status'] = 'FAIL';
            $report['qualification_status'] = 'NOT_QUALIFIED';
            $existingErrors = is_array($report['errors'] ?? null) ? $report['errors'] : [];
            $existingErrors[] = 'Evidence write failed: ' . $e->getMessage();
            $report['errors'] = $existingErrors;
        }

        return $report;
    }
}

<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Tooling;

use Maatify\Settings\Tooling\ReleaseArtifactPolicy;
use Maatify\Settings\Tooling\ReleaseArtifactVerifier;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/ReleaseArtifactVerifier.php';

/**
 * Positive and negative unit tests for the repository-owned mechanical Release
 * Artifact Verification (RAV) engine and subprocess/environment policy
 * (CI_WORKFLOW_STANDARD 10.2.0 §§2.5–2.5.2).
 */
final class ReleaseArtifactVerifierTest extends TestCase
{
    public function testSubprocessRunnerDrainsLargeStderrBeforeStdoutWithoutDeadlock(): void
    {
        $env = ReleaseArtifactPolicy::cleanEnvironment();
        $cwd = dirname(__DIR__, 3);

        // Child writes 256 KiB to STDERR (exceeding OS pipe buffer) before writing STDOUT and exiting 0.
        $ok = ReleaseArtifactPolicy::runCommand(
            [PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("E", 262144)); fwrite(STDOUT, "OK_STDOUT");'],
            $cwd,
            $env,
        );
        self::assertSame(0, $ok['exit_code']);
        self::assertSame(262144, strlen($ok['stderr']));
        self::assertSame('OK_STDOUT', $ok['stdout']);

        // Child writes 256 KiB to STDERR + STDOUT and exits non-zero (42).
        $fail = ReleaseArtifactPolicy::runCommand(
            [PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("X", 262144)); fwrite(STDOUT, "FAIL_OUT"); exit(42);'],
            $cwd,
            $env,
        );
        self::assertSame(42, $fail['exit_code']);
        self::assertSame(262144, strlen($fail['stderr']));
        self::assertSame('FAIL_OUT', $fail['stdout']);
    }

    public function testCleanEnvironmentStripsAllComposerAndGitOverridesIncludingRepoPackagist(): void
    {
        $previous = [
            'COMPOSER_REPO_PACKAGIST' => getenv('COMPOSER_REPO_PACKAGIST'),
            'COMPOSER_AUTH' => getenv('COMPOSER_AUTH'),
            'COMPOSER' => getenv('COMPOSER'),
            'GIT_DIR' => getenv('GIT_DIR'),
            'GIT_WORK_TREE' => getenv('GIT_WORK_TREE'),
        ];

        try {
            putenv('COMPOSER_REPO_PACKAGIST=https://mirror.invalid');
            putenv('COMPOSER_AUTH={"http-basic":{}}');
            putenv('COMPOSER=other.json');
            putenv('GIT_DIR=/tmp/fake-git');
            putenv('GIT_WORK_TREE=/tmp/fake-tree');

            $clean = ReleaseArtifactPolicy::cleanEnvironment(['COMPOSER_HOME' => '/tmp/isolated-home']);

            self::assertArrayNotHasKey('COMPOSER_REPO_PACKAGIST', $clean);
            self::assertArrayNotHasKey('COMPOSER_AUTH', $clean);
            self::assertArrayNotHasKey('COMPOSER', $clean);
            self::assertArrayNotHasKey('GIT_DIR', $clean);
            self::assertArrayNotHasKey('GIT_WORK_TREE', $clean);
            self::assertSame('1', $clean['GIT_NO_REPLACE_OBJECTS']);
            self::assertSame('1', $clean['COMPOSER_NO_INTERACTION']);
            self::assertSame('/tmp/isolated-home', $clean['COMPOSER_HOME']);
        } finally {
            foreach ($previous as $key => $val) {
                putenv($val === false ? $key : $key . '=' . $val);
            }
        }
    }

    public function testEarlyFailureOverwritesStalePassEvidenceFileAndRecordsWriteStatus(): void
    {
        $work = ReleaseArtifactPolicy::createTempDir('maatify-rav-early-');

        try {
            $evidencePath = $work . '/rav-evidence.json';
            file_put_contents($evidencePath, json_encode(['mechanical_status' => 'PASS'], JSON_THROW_ON_ERROR));

            $verifier = new ReleaseArtifactVerifier();
            $report = $verifier->verify(dirname(__DIR__, 3), 'not-a-semver', 'deadbeef', $evidencePath);

            self::assertSame('FAIL', $report['mechanical_status']);
            self::assertTrue($report['evidence_written']);
            self::assertSame($evidencePath, $report['evidence_path']);
            self::assertIsString($report['evidence_sha256']);

            $written = json_decode((string) file_get_contents($evidencePath), true);
            self::assertIsArray($written);
            self::assertSame('FAIL', $written['mechanical_status'], 'Stale PASS file must be overwritten with FAIL report.');
        } finally {
            ReleaseArtifactPolicy::removeDirectory($work);
        }
    }

    public function testRejectsUnresolvedCommitSha(): void
    {
        $verifier = new ReleaseArtifactVerifier();
        $report = $verifier->verify(
            dirname(__DIR__, 3),
            '1.0.0-rc.1',
            str_repeat('0', 40),
        );

        self::assertSame('FAIL', $report['mechanical_status']);
        self::assertFalse($report['evidence_written']);
        self::assertStringContainsString('does not resolve', self::errorsAsText($report));
    }

    public function testPositiveIsolatedCandidatePassesBothArchivesBlobsAndIgnoresDirtyWorktree(): void
    {
        $fixture = $this->createSyntheticCandidateRepo();

        try {
            $repo = $fixture['repo'];
            $sha = $fixture['sha'];
            $evidenceOut = $fixture['work'] . '/rav-evidence.json';

            // Pollute the working tree AFTER the commit to prove RAV never mixes worktree with candidate SHA.
            file_put_contents($repo . '/.env', "SECRET_TOKEN=must-not-leak\n");
            file_put_contents($repo . '/README.md', "DIRTY WORKTREE CONTENT WITHOUT TARGET\n");

            $verifier = new ReleaseArtifactVerifier();
            $report = $verifier->verify($repo, '1.0.0-rc.1', $sha, $evidenceOut);

            self::assertSame('PASS', $report['mechanical_status'], self::errorsAsText($report));
            self::assertTrue($report['candidate_blobs_verified']);
            self::assertTrue($report['evidence_written']);
            self::assertSame('NOT_QUALIFIED_BY_MECHANICAL_RUN_ALONE', $report['qualification_status']);
            self::assertSame($sha, $report['candidate_sha']);
            self::assertSame('1.0.0-rc.1', $report['target']);
            self::assertFileExists($evidenceOut);

            self::assertIsArray($report['archives']);
            self::assertTrue($report['archives']['archives_byte_equivalent']);
            self::assertIsArray($report['archives']['git']);
            self::assertIsArray($report['archives']['composer']);
            self::assertIsArray($report['archives']['git']['file_hashes']);
            self::assertArrayNotHasKey('AGENTS.md', $report['archives']['git']['file_hashes']);
            self::assertArrayNotHasKey('.env', $report['archives']['git']['file_hashes']);
            self::assertArrayHasKey('README.md', $report['archives']['git']['file_hashes']);
            self::assertArrayHasKey('schema/settings.sql', $report['archives']['git']['file_hashes']);

            self::assertIsArray($report['obligations']);
            self::assertIsArray($report['obligations']['RP-NO-FALSE-PUB']);
            self::assertSame('PENDING_LEAD_SEMANTIC_REVIEW', $report['obligations']['RP-NO-FALSE-PUB']['semantic_status']);
            self::assertIsArray($report['obligations']['RP-INSTALL']);
            self::assertSame('PASS', $report['obligations']['RP-INSTALL']['mechanical_status']);
            self::assertSame('PENDING_LEAD_SEMANTIC_REVIEW', $report['obligations']['RP-INSTALL']['semantic_status']);
        } finally {
            ReleaseArtifactPolicy::removeDirectory($fixture['work']);
        }
    }

    public function testFailsWhenCandidateContainsDifferentRavEngineFile(): void
    {
        $fixture = $this->createSyntheticCandidateRepo(
            extraFiles: [
                'scripts/verify-release-artifact.php' => "<?php\n// mismatched verifier script\n",
            ],
        );

        try {
            $verifier = new ReleaseArtifactVerifier();
            $report = $verifier->verify($fixture['repo'], '1.0.0-rc.1', $fixture['sha']);

            self::assertSame('FAIL', $report['mechanical_status']);
            self::assertStringContainsString('does not match the exact blob in candidate SHA', self::errorsAsText($report));
        } finally {
            ReleaseArtifactPolicy::removeDirectory($fixture['work']);
        }
    }

    public function testFailsWhenProhibitedGovernanceOrSecretFileEntersArchive(): void
    {
        $fixture = $this->createSyntheticCandidateRepo(excludeGovernance: false);

        try {
            $verifier = new ReleaseArtifactVerifier();
            $report = $verifier->verify($fixture['repo'], '1.0.0-rc.1', $fixture['sha']);

            self::assertSame('FAIL', $report['mechanical_status']);
            self::assertIsArray($report['obligations']);
            self::assertIsArray($report['obligations']['RP-DIST']);
            self::assertSame('FAIL', $report['obligations']['RP-DIST']['mechanical_status']);
            self::assertStringContainsString('AGENTS.md', self::errorsAsText($report));
        } finally {
            ReleaseArtifactPolicy::removeDirectory($fixture['work']);
        }
    }

    public function testFailsWhenRequiredFileIsExcludedFromArchive(): void
    {
        $fixture = $this->createSyntheticCandidateRepo(extraGitattributes: "/llms.txt export-ignore\n");

        try {
            $verifier = new ReleaseArtifactVerifier();
            $report = $verifier->verify($fixture['repo'], '1.0.0-rc.1', $fixture['sha']);

            self::assertSame('FAIL', $report['mechanical_status']);
            self::assertIsArray($report['obligations']);
            self::assertIsArray($report['obligations']['RP-FILES']);
            self::assertSame('FAIL', $report['obligations']['RP-FILES']['mechanical_status']);
            self::assertStringContainsString('llms.txt', self::errorsAsText($report));
        } finally {
            ReleaseArtifactPolicy::removeDirectory($fixture['work']);
        }
    }

    public function testFailsWhenRetainedDocumentLinksToExcludedGovernanceFile(): void
    {
        $fixture = $this->createSyntheticCandidateRepo(
            readmeExtra: "\nSee [internal governance](AGENTS.md).\n",
        );

        try {
            $verifier = new ReleaseArtifactVerifier();
            $report = $verifier->verify($fixture['repo'], '1.0.0-rc.1', $fixture['sha']);

            self::assertSame('FAIL', $report['mechanical_status']);
            self::assertIsArray($report['obligations']);
            self::assertIsArray($report['obligations']['RP-FILES']);
            self::assertSame('FAIL', $report['obligations']['RP-FILES']['mechanical_status']);
            self::assertStringContainsString('Broken relative link', self::errorsAsText($report));
        } finally {
            ReleaseArtifactPolicy::removeDirectory($fixture['work']);
        }
    }

    public function testChangelogStructureIgnoresHeadingsInsideFencedCodeBlocks(): void
    {
        $verifier = new ReleaseArtifactVerifier();

        // Negative: target heading ONLY inside a fenced code block MUST FAIL
        $fencedOnly = "# Changelog\n\n```markdown\n## [1.0.0-rc.1]\n```\n";
        self::assertFalse($verifier->checkChangelogStructure($fencedOnly, '1.0.0-rc.1')['ok']);

        // Positive: real undated target outside fences + illustrative dated/duplicate heading inside fence MUST PASS
        $withExampleFence = "# Changelog\n\n## [1.0.0-rc.1]\n\n### Added\n\nExample template:\n\n```markdown\n## [1.0.0-rc.1] - 2026-01-01\n## [1.0.0-rc.1]\n```\n";
        self::assertTrue($verifier->checkChangelogStructure($withExampleFence, '1.0.0-rc.1')['ok']);

        // Negative: premature date outside fence
        self::assertFalse($verifier->checkChangelogStructure("# Changelog\n\n## [1.0.0-rc.1] - 2026-12-18\n", '1.0.0-rc.1')['ok']);

        // Negative: duplicate outside fence
        self::assertFalse($verifier->checkChangelogStructure("# Changelog\n\n## [1.0.0-rc.1]\n\n## [1.0.0-rc.1]\n", '1.0.0-rc.1')['ok']);

        // Positive: optional [Unreleased] above target
        self::assertTrue($verifier->checkChangelogStructure("# Changelog\n\n## [Unreleased]\n\n## [1.0.0-rc.1]\n", '1.0.0-rc.1')['ok']);
    }

    public function testSymlinkThrowableInCandidateOverwritesStalePassEvidenceFile(): void
    {
        $fixture = $this->createSyntheticCandidateRepo(addSymlink: true);

        try {
            $evidencePath = $fixture['work'] . '/rav-evidence.json';
            file_put_contents($evidencePath, json_encode(['mechanical_status' => 'PASS'], JSON_THROW_ON_ERROR));

            $verifier = new ReleaseArtifactVerifier();
            $report = $verifier->verify($fixture['repo'], '1.0.0-rc.1', $fixture['sha'], $evidencePath);

            self::assertSame('FAIL', $report['mechanical_status']);
            self::assertTrue($report['evidence_written']);
            self::assertStringContainsString('Unexpected symlink', self::errorsAsText($report));

            $written = json_decode((string) file_get_contents($evidencePath), true);
            self::assertIsArray($written);
            self::assertSame('FAIL', $written['mechanical_status'], 'Throwable path must overwrite stale PASS evidence.');
        } finally {
            ReleaseArtifactPolicy::removeDirectory($fixture['work']);
        }
    }

    public function testReadmeMechanicalRequiresExactCommandAndAllowsPermittedHistoricalCommandForLeadReview(): void
    {
        $verifier = new ReleaseArtifactVerifier();

        // Negative F8-R2-04: .10 prefix must NOT satisfy target .1 in RP-ID-TARGET or RP-INSTALL
        $prefixMismatch = $verifier->checkReadmeMechanical(
            "Target 1.0.0-rc.10\n\n## Installation\n\n```bash\ncomposer require maatify/php-settings:1.0.0-rc.10\n```\n",
            '1.0.0-rc.1',
        );
        self::assertFalse($prefixMismatch['id_target']['ok']);
        self::assertFalse($prefixMismatch['install']['ok']);

        // Negative: unqualified generic install command
        $generic = $verifier->checkReadmeMechanical(
            "Target 1.0.0-rc.1\n\n## Installation\n\n```bash\ncomposer require maatify/php-settings\n```\n",
            '1.0.0-rc.1',
        );
        self::assertFalse($generic['install']['ok']);

        // Negative: missing exact target command
        $wrongTarget = $verifier->checkReadmeMechanical(
            "Target 1.0.0-rc.1\n\n## Installation\n\n```bash\ncomposer require maatify/php-settings:1.0.0\n```\n",
            '1.0.0-rc.1',
        );
        self::assertFalse($wrongTarget['install']['ok']);

        // Positive: exact target command alongside a time-scoped historical RC command (Presentation §8.1.2)
        $withHistorical = $verifier->checkReadmeMechanical(
            "Target 1.0.0\n\n## Installation\n\n```bash\ncomposer require maatify/php-settings:1.0.0\n```\n\nHistorical RC at qualification:\n\n```bash\ncomposer require maatify/php-settings:1.0.0-rc.1\n```\n",
            '1.0.0',
        );
        self::assertTrue($withHistorical['id_target']['ok']);
        self::assertTrue($withHistorical['install']['ok']);
    }

    public function testSecurityMechanicalChecksTargetPresenceAndLeavesSemanticSupportJudgmentToLead(): void
    {
        $verifier = new ReleaseArtifactVerifier();

        // Negative F8-R2-04: .10 prefix must NOT satisfy target .1
        $prefixMismatch = $verifier->checkSecurityMechanical(
            "# Security Policy\n\n## Supported versions\n\nRelease artifact lifecycle: 1.0.0-rc.10. No supported Stable release line.\n",
            '1.0.0-rc.1',
        );
        self::assertFalse($prefixMismatch['ok']);

        // Negative: missing target identity in Supported versions
        $missingTarget = $verifier->checkSecurityMechanical(
            "# Security Policy\n\n## Supported versions\n\nNo supported Stable release line.\n",
            '1.0.0-rc.1',
        );
        self::assertFalse($missingTarget['ok']);

        // Positive: RC target alongside an existing supported 1.x Stable line (Presentation §20.2 example)
        $existingStable = $verifier->checkSecurityMechanical(
            "# Security Policy\n\n## Supported versions\n\nArtifact lifecycle: 1.1.0-rc.1. The actively supported release line is 1.x.\n",
            '1.1.0-rc.1',
        );
        self::assertTrue($existingStable['ok']);

        // Positive: first RC with no supported Stable line
        $firstRc = $verifier->checkSecurityMechanical(
            "# Security Policy\n\n## Supported versions\n\nRelease artifact lifecycle: 1.0.0-rc.1. No supported Stable release line.\n",
            '1.0.0-rc.1',
        );
        self::assertTrue($firstRc['ok']);
    }

    /**
     * Builds a minimal self-contained Git repository representing a candidate SHA.
     *
     * @param array<string, string> $extraFiles
     * @return array{work: string, repo: string, sha: string}
     */
    private function createSyntheticCandidateRepo(
        bool $excludeGovernance = true,
        string $extraGitattributes = '',
        string $readmeExtra = '',
        array $extraFiles = [],
        bool $addSymlink = false,
    ): array {
        $work = ReleaseArtifactPolicy::createTempDir('maatify-rav-test-');
        $repo = $work . '/repo';

        foreach ([
            $repo . '/src',
            $repo . '/examples',
            $repo . '/docs/guides',
            $repo . '/docs/decisions',
            $repo . '/docs/php-engineering-standards',
            $repo . '/.agents/skills',
            $repo . '/.claude/skills',
            $repo . '/schema',
        ] as $dir) {
            mkdir($dir, 0700, true);
        }

        $gitattributes = $excludeGovernance
            ? "/AGENTS.md export-ignore\n/.agents export-ignore\n/.claude export-ignore\n/docs/php-engineering-standards export-ignore\n/docs/decisions export-ignore\n"
            : '';
        $gitattributes .= $extraGitattributes;

        $composerJson = json_encode([
            'name' => 'maatify/php-settings',
            'description' => 'Synthetic candidate test package.',
            'type' => 'library',
            'license' => 'proprietary',
            'autoload' => ['psr-4' => ['Maatify\\Settings\\' => 'src/']],
            'require' => ['php' => '^8.4'],
            'minimum-stability' => 'stable',
            'prefer-stable' => true,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        file_put_contents($repo . '/.gitattributes', $gitattributes);
        file_put_contents($repo . '/composer.json', $composerJson . "\n");
        file_put_contents(
            $repo . '/README.md',
            "# Settings\n\n## Installation\n\nRelease artifact identity: `1.0.0-rc.1`.\nPublication State at qualification: `unpublished`.\n\n```bash\ncomposer require maatify/php-settings:1.0.0-rc.1\n```\n" . $readmeExtra,
        );
        file_put_contents($repo . '/LICENSE', "Proprietary License\n");
        file_put_contents($repo . '/CHANGELOG.md', "# Changelog\n\n## [1.0.0-rc.1]\n\n### Added\n\n- Initial RC.\n");
        file_put_contents(
            $repo . '/SECURITY.md',
            "# Security Policy\n\n## Supported versions\n\nRelease artifact lifecycle identity: `1.0.0-rc.1`. Currently no supported Stable release line.\n",
        );
        file_put_contents($repo . '/SETTINGS_PACKAGE_REFERENCE.md', "# Settings Package Reference\n");
        file_put_contents($repo . '/llms.txt', "# maatify/php-settings\n\n> Summary.\n\n## Docs\n\n- [README](README.md): overview\n");
        file_put_contents($repo . '/docs/guides/USAGE_GUIDE.md', "# Usage Guide\n");
        file_put_contents($repo . '/schema/settings.sql', "CREATE TABLE maa_settings_settings (id INT PRIMARY KEY);\n");
        file_put_contents($repo . '/src/Marker.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Maatify\\Settings;\n\nfinal class Marker {}\n");
        file_put_contents($repo . '/examples/01-demo.php', "<?php\n\ndeclare(strict_types=1);\n");
        file_put_contents($repo . '/AGENTS.md', "# Internal Agents Instructions\n");
        file_put_contents($repo . '/.agents/skills/dummy.md', "skill\n");
        file_put_contents($repo . '/.claude/skills/dummy.md', "adapter\n");
        file_put_contents($repo . '/docs/php-engineering-standards/STANDARDS_MANIFEST.md', "manifest\n");
        file_put_contents($repo . '/docs/decisions/DECISIONS_INDEX.md', "decisions\n");

        foreach ($extraFiles as $rel => $content) {
            $target = $repo . '/' . $rel;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0700, true);
            }
            file_put_contents($target, $content);
        }

        if ($addSymlink) {
            symlink('README.md', $repo . '/bad-link');
        }

        $env = ReleaseArtifactPolicy::cleanEnvironment([
            'GIT_AUTHOR_NAME' => 'Test',
            'GIT_AUTHOR_EMAIL' => 'test@example.com',
            'GIT_COMMITTER_NAME' => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.com',
        ]);

        self::assertSame(0, ReleaseArtifactPolicy::runCommand(['git', 'init', '--quiet', '-b', 'main'], $repo, $env)['exit_code']);
        self::assertSame(0, ReleaseArtifactPolicy::runCommand(['git', 'add', '-A'], $repo, $env)['exit_code']);
        self::assertSame(0, ReleaseArtifactPolicy::runCommand(['git', 'commit', '--quiet', '-m', 'Candidate commit'], $repo, $env)['exit_code']);
        $rev = ReleaseArtifactPolicy::runCommand(['git', 'rev-parse', 'HEAD'], $repo, $env);
        self::assertSame(0, $rev['exit_code']);

        return [
            'work' => $work,
            'repo' => $repo,
            'sha' => trim($rev['stdout']),
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function errorsAsText(array $report): string
    {
        if (!isset($report['errors']) || !is_array($report['errors'])) {
            return '';
        }

        return implode("\n", array_filter($report['errors'], is_string(...)));
    }
}

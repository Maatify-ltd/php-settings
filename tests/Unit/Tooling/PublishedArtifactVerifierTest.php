<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Tooling;

use Maatify\Settings\Tooling\PublishedArtifactVerifier;
use Maatify\Settings\Tooling\ReleaseArtifactPolicy;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PublishedArtifactVerifier.php';

/**
 * Positive and negative fixture-based and subprocess-stubbed unit tests for Published
 * Artifact Verification (PAV) guards (CI_WORKFLOW_STANDARD 10.2.0 §2.6,
 * COMPOSER_PACKAGE_STANDARD 11.0.0 §26).
 *
 * Tests all fail-closed guards with controlled local fixtures without performing any
 * publication or claiming PAV PASS for an unpublished version.
 */
final class PublishedArtifactVerifierTest extends TestCase
{
    private const QUALIFIED_SHA = '19176d83a9d4c42c3617a1f32c0c067854947207';
    private const CANDIDATE_TREE_SHA = '2664c2f7cd9e7c70a535b4dcff1818e41372de43';
    private const APPROVED_DIST_URL = 'https://api.github.com/repos/Maatify-ltd/php-settings/zipball/' . self::QUALIFIED_SHA;
    private const APPROVED_SOURCE_URL = 'https://github.com/Maatify-ltd/php-settings.git';

    public function testValidateInputsRequiresCompleteBothArchivesObligationsReleaseFacingHashesAndLeadBinding(): void
    {
        $work = ReleaseArtifactPolicy::createTempDir('maatify-pav-test-');

        try {
            $verifier = new PublishedArtifactVerifier();
            $ravPath = $work . '/rav.json';

            $fullPayload = $this->buildCompleteRavPayload();
            $fullRavSha = $this->writeJsonAndHash($ravPath, $fullPayload);

            // Positive: complete retained RAV evidence bound by exact SHA-256
            $ok = $verifier->validateInputsAndRavEvidence(
                '1.0.0-rc.1',
                self::QUALIFIED_SHA,
                $ravPath,
                'https://github.com/Maatify-ltd/php-settings/issues/7#issuecomment-1',
                $fullRavSha,
            );
            self::assertTrue($ok['ok'], implode("\n", $ok['errors']));
            self::assertSame($fullRavSha, $ok['rav_evidence_sha256']);

            // Negative 1: mismatched Lead-accepted RAV SHA-256
            $badBinding = $verifier->validateInputsAndRavEvidence(
                '1.0.0-rc.1',
                self::QUALIFIED_SHA,
                $ravPath,
                'https://github.com/Maatify-ltd/php-settings/issues/7#issuecomment-1',
                str_repeat('f', 64),
            );
            self::assertFalse($badBinding['ok']);
            self::assertStringContainsString('--lead-acceptance-rav-sha256', implode("\n", $badBinding['errors']));

            // Negative 2: missing composer archive (second archive required)
            $missingComposer = $fullPayload;
            unset($missingComposer['archives']['composer']);
            $sha2 = $this->writeJsonAndHash($ravPath, $missingComposer);
            $res2 = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'ref', $sha2);
            self::assertFalse($res2['ok']);
            self::assertStringContainsString('missing "composer" archive', implode("\n", $res2['errors']));

            // Negative 3: release_facing_hashes mismatch against archive file_hashes
            $badRf = $fullPayload;
            $badRf['release_facing_hashes']['README.md']['composer_archive_sha256'] = str_repeat('e', 64);
            $sha3 = $this->writeJsonAndHash($ravPath, $badRf);
            $res3 = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'ref', $sha3);
            self::assertFalse($res3['ok']);
            self::assertStringContainsString('release_facing_hashes', implode("\n", $res3['errors']));

            // Negative 4: missing/failing mechanical obligation
            $badObligation = $fullPayload;
            $badObligation['obligations']['RP-DIST']['mechanical_status'] = 'FAIL';
            $sha4 = $this->writeJsonAndHash($ravPath, $badObligation);
            $res4 = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'ref', $sha4);
            self::assertFalse($res4['ok']);
            self::assertStringContainsString('RP-DIST', implode("\n", $res4['errors']));

            // Negative 5: incomplete archive missing required file (llms.txt)
            $missingReq = $fullPayload;
            unset($missingReq['archives']['git']['file_hashes']['llms.txt']);
            $missingReq['archives']['git']['file_count'] = count($missingReq['archives']['git']['file_hashes']);
            $sha5 = $this->writeJsonAndHash($ravPath, $missingReq);
            $res5 = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'ref', $sha5);
            self::assertFalse($res5['ok']);
            self::assertStringContainsString('missing required file "llms.txt"', implode("\n", $res5['errors']));
        } finally {
            ReleaseArtifactPolicy::removeDirectory($work);
        }
    }

    public function testEffectiveConfigEnforcesDistSecureHttpAndPackagistOnly(): void
    {
        $verifier = new PublishedArtifactVerifier();

        $goodConfig = "[preferred-install] dist\n[secure-http] true\n[repositories.packagist.org.type] composer\n[repositories.packagist.org.url] https://repo.packagist.org\n";
        self::assertTrue($verifier->evaluateEffectiveConfig($goodConfig)['ok']);

        // Negative: custom mirror/path repository injected
        $badRepo = $goodConfig . "[repositories.custom.url] https://evil.example\n";
        self::assertFalse($verifier->evaluateEffectiveConfig($badRepo)['ok']);

        // Negative: preferred-install is source
        $badInstall = str_replace('[preferred-install] dist', '[preferred-install] source', $goodConfig);
        self::assertFalse($verifier->evaluateEffectiveConfig($badInstall)['ok']);

        // Negative: secure-http disabled
        $badHttp = str_replace('[secure-http] true', '[secure-http] false', $goodConfig);
        self::assertFalse($verifier->evaluateEffectiveConfig($badHttp)['ok']);

        // Negative: prefix bypasses must fail (exact line match required)
        $prefixUrl = str_replace('https://repo.packagist.org', 'https://repo.packagist.org.evil.example', $goodConfig);
        self::assertFalse($verifier->evaluateEffectiveConfig($prefixUrl)['ok']);
        $prefixInstall = str_replace('[preferred-install] dist', '[preferred-install] dist-override', $goodConfig);
        self::assertFalse($verifier->evaluateEffectiveConfig($prefixInstall)['ok']);
    }

    public function testChannelMetadataRequiresExactVersionApprovedGitHubDistAndQualifiedSha(): void
    {
        $verifier = new PublishedArtifactVerifier();

        $good = $verifier->evaluateChannelMetadata([
            'name' => 'maatify/php-settings',
            'versions' => ['1.0.0-rc.1'],
            'dist' => [
                'type' => 'zip',
                'url' => self::APPROVED_DIST_URL,
                'reference' => self::QUALIFIED_SHA,
            ],
            'source' => [
                'type' => 'git',
                'url' => self::APPROVED_SOURCE_URL,
                'reference' => self::QUALIFIED_SHA,
            ],
        ], '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertTrue($good['ok'], implode("\n", $good['errors']));
        self::assertSame('1.0.0-rc.1', $good['details']['resolved_version']);

        // Negative: source-only (no dist exposed)
        $sourceOnly = $verifier->evaluateChannelMetadata([
            'name' => 'maatify/php-settings',
            'versions' => ['1.0.0-rc.1'],
            'source' => [
                'type' => 'git',
                'url' => self::APPROVED_SOURCE_URL,
                'reference' => self::QUALIFIED_SHA,
            ],
        ], '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertFalse($sourceOnly['ok']);
        self::assertStringContainsString('source-only', implode("\n", $sourceOnly['errors']));

        // Negative: foreign dist URL from another repository/channel
        $foreignDist = $verifier->evaluateChannelMetadata([
            'name' => 'maatify/php-settings',
            'versions' => ['1.0.0-rc.1'],
            'dist' => [
                'type' => 'zip',
                'url' => 'https://mirror.example/maatify-php-settings.zip',
                'reference' => self::QUALIFIED_SHA,
            ],
        ], '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertFalse($foreignDist['ok']);
        self::assertStringContainsString('does not match approved GitHub dist', implode("\n", $foreignDist['errors']));

        // Negative: returned version mismatch
        $wrongVersion = $verifier->evaluateChannelMetadata([
            'name' => 'maatify/php-settings',
            'versions' => ['1.0.0-rc.2'],
            'dist' => [
                'type' => 'zip',
                'url' => self::APPROVED_DIST_URL,
                'reference' => self::QUALIFIED_SHA,
            ],
        ], '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertFalse($wrongVersion['ok']);
        self::assertStringContainsString('does not confirm exact target version', implode("\n", $wrongVersion['errors']));
    }

    public function testInstalledMetadataReconcilesWithPreInstallChannelAndRejectsSourceFallback(): void
    {
        $verifier = new PublishedArtifactVerifier();

        $channelDetails = [
            'dist_type' => 'zip',
            'dist_url' => self::APPROVED_DIST_URL,
            'dist_reference' => self::QUALIFIED_SHA,
            'source_reference' => self::QUALIFIED_SHA,
        ];

        $validInstalled = [
            'packages' => [
                [
                    'name' => 'maatify/php-settings',
                    'version' => '1.0.0-rc.1',
                    'installation-source' => 'dist',
                    'dist' => [
                        'type' => 'zip',
                        'url' => self::APPROVED_DIST_URL,
                        'reference' => self::QUALIFIED_SHA,
                    ],
                    'source' => [
                        'type' => 'git',
                        'url' => self::APPROVED_SOURCE_URL,
                        'reference' => self::QUALIFIED_SHA,
                    ],
                ],
            ],
        ];
        $pass = $verifier->evaluateInstalledMetadata($validInstalled, '1.0.0-rc.1', self::QUALIFIED_SHA, $channelDetails);
        self::assertTrue($pass['ok'], implode("\n", $pass['errors']));

        // Negative: fallback to source
        $sourceFallback = $validInstalled;
        $sourceFallback['packages'][0]['installation-source'] = 'source';
        self::assertFalse($verifier->evaluateInstalledMetadata($sourceFallback, '1.0.0-rc.1', self::QUALIFIED_SHA, $channelDetails)['ok']);

        // Negative: installed dist.url diverges from pre-install channel metadata
        $divergentUrl = $validInstalled;
        $divergentUrl['packages'][0]['dist']['url'] = 'https://github.com/Maatify-ltd/php-settings/archive/' . self::QUALIFIED_SHA . '.zip';
        $divRes = $verifier->evaluateInstalledMetadata($divergentUrl, '1.0.0-rc.1', self::QUALIFIED_SHA, $channelDetails);
        self::assertFalse($divRes['ok']);
        self::assertStringContainsString('does not match pre-install channel metadata', implode("\n", $divRes['errors']));

        // Negative: source.reference exposed pre-install must not disappear in installed metadata (F8-R2-02)
        $droppedSource = $validInstalled;
        unset($droppedSource['packages'][0]['source']);
        $dropRes = $verifier->evaluateInstalledMetadata($droppedSource, '1.0.0-rc.1', self::QUALIFIED_SHA, $channelDetails);
        self::assertFalse($dropRes['ok']);
        self::assertStringContainsString('omitted source.reference', implode("\n", $dropRes['errors']));

        // Positive: absence of source is still allowed when channel did not expose source
        $noSourceChannel = $channelDetails;
        $noSourceChannel['source_reference'] = null;
        $noSourcePass = $verifier->evaluateInstalledMetadata($droppedSource, '1.0.0-rc.1', self::QUALIFIED_SHA, $noSourceChannel);
        self::assertTrue($noSourcePass['ok'], implode("\n", $noSourcePass['errors']));
    }

    public function testEndToEndPavRunsRealComposerPreflightOnGeneratedManifestAndHandlesSymlinkThrowable(): void
    {
        $work = ReleaseArtifactPolicy::createTempDir('maatify-pav-e2e-');
        $prevPackagist = getenv('COMPOSER_REPO_PACKAGIST');

        try {
            putenv('COMPOSER_REPO_PACKAGIST=https://poisoned-mirror.invalid');

            $files = $this->fixtureFiles();
            $ravPayload = $this->buildCompleteRavPayload($files);
            $ravPath = $work . '/rav-evidence.json';
            $ravSha = $this->writeJsonAndHash($ravPath, $ravPayload);
            $pavOut = $work . '/pav-evidence.json';

            $capturedEnvs = [];
            $realPreflightCommands = [];
            $hybridRunner = static function (array $command, string $cwd, array $env) use (&$capturedEnvs, &$realPreflightCommands, $files): array {
                /** @var list<string> $command */
                /** @var array<string, string> $env */
                $capturedEnvs[] = $env;
                $sub = $command[1] ?? '';

                // Execute REAL installed Composer for preflight (--version, validate, config --list)
                // directly against the manifest generated by PublishedArtifactVerifier (no network).
                if (in_array($sub, ['--version', 'validate', 'config'], true)) {
                    $realPreflightCommands[] = $sub;

                    return ReleaseArtifactPolicy::runCommand($command, $cwd, $env);
                }

                if ($sub === 'show') {
                    return [
                        'exit_code' => 0,
                        'stdout' => json_encode([
                            'name' => 'maatify/php-settings',
                            'versions' => ['1.0.0-rc.1'],
                            'dist' => [
                                'type' => 'zip',
                                'url' => self::APPROVED_DIST_URL,
                                'reference' => self::QUALIFIED_SHA,
                            ],
                            'source' => [
                                'type' => 'git',
                                'url' => self::APPROVED_SOURCE_URL,
                                'reference' => self::QUALIFIED_SHA,
                            ],
                        ], JSON_THROW_ON_ERROR),
                        'stderr' => '',
                    ];
                }
                if ($sub === 'update') {
                    $installedDir = $cwd . '/vendor/maatify/php-settings';
                    $composerDir = $cwd . '/vendor/composer';
                    mkdir($installedDir . '/docs/guides', 0700, true);
                    mkdir($installedDir . '/schema', 0700, true);
                    mkdir($installedDir . '/src', 0700, true);
                    mkdir($composerDir, 0700, true);

                    foreach ($files as $rel => $content) {
                        file_put_contents($installedDir . '/' . $rel, $content);
                    }
                    file_put_contents($composerDir . '/installed.json', json_encode([
                        'packages' => [
                            [
                                'name' => 'maatify/php-settings',
                                'version' => '1.0.0-rc.1',
                                'installation-source' => 'dist',
                                'dist' => [
                                    'type' => 'zip',
                                    'url' => self::APPROVED_DIST_URL,
                                    'reference' => self::QUALIFIED_SHA,
                                ],
                                'source' => [
                                    'type' => 'git',
                                    'url' => self::APPROVED_SOURCE_URL,
                                    'reference' => self::QUALIFIED_SHA,
                                ],
                            ],
                        ],
                    ], JSON_THROW_ON_ERROR));

                    return ['exit_code' => 0, 'stdout' => "Installed\n", 'stderr' => ''];
                }

                return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'unexpected command'];
            };

            $verifier = new PublishedArtifactVerifier($hybridRunner);
            $report = $verifier->verify('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'PR#8-lead-acceptance', $ravSha, $pavOut);

            self::assertSame('PASS', $report['pav_integrity_status'], implode("\n", is_array($report['errors'] ?? null) ? array_filter($report['errors'], is_string(...)) : []));
            self::assertSame(['--version', 'validate', 'config'], $realPreflightCommands);
            self::assertTrue($report['evidence_written']);
            self::assertSame($ravSha, $report['rav_evidence_sha256']);
            self::assertIsString($report['installed_package_path']);
            self::assertIsArray($report['tree_verification']);
            self::assertIsArray($report['tree_verification']['installed_file_hashes']);
            self::assertArrayHasKey('README.md', $report['tree_verification']['installed_file_hashes']);
            self::assertNotEmpty($capturedEnvs);
            foreach ($capturedEnvs as $env) {
                self::assertArrayNotHasKey('COMPOSER_REPO_PACKAGIST', $env);
            }

            // Negative F8-R2-03: Throwable (symlink in installed tree) overwrites prior PASS evidence with NOT_PASS
            $symlinkRunner = static function (array $command, string $cwd, array $env) use ($hybridRunner): array {
                /** @var list<string> $command */
                /** @var array<string, string> $env */
                $res = $hybridRunner($command, $cwd, $env);
                if (($command[1] ?? '') === 'update' && $res['exit_code'] === 0) {
                    symlink($cwd . '/vendor/maatify/php-settings/README.md', $cwd . '/vendor/maatify/php-settings/bad-link');
                }

                return $res;
            };
            $symlinkVerifier = new PublishedArtifactVerifier($symlinkRunner);
            $symlinkReport = $symlinkVerifier->verify('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'PR#8-lead-acceptance', $ravSha, $pavOut);
            self::assertSame('NOT_PASS', $symlinkReport['pav_integrity_status']);
            self::assertTrue($symlinkReport['evidence_written']);
            self::assertStringContainsString('Unexpected symlink', implode("\n", is_array($symlinkReport['errors'] ?? null) ? array_filter($symlinkReport['errors'], is_string(...)) : []));
            $overwritten = json_decode((string) file_get_contents($pavOut), true);
            self::assertIsArray($overwritten);
            self::assertSame('NOT_PASS', $overwritten['pav_integrity_status']);

            // Negative end-to-end: config command failure
            $failingConfigVerifier = new PublishedArtifactVerifier(static function (array $command): array {
                if (($command[1] ?? '') === '--version' || ($command[1] ?? '') === 'validate') {
                    return ['exit_code' => 0, 'stdout' => "ok\n", 'stderr' => ''];
                }

                return ['exit_code' => 1, 'stdout' => '', 'stderr' => 'config error'];
            });
            $failedReport = $failingConfigVerifier->verify('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'PR#8-lead-acceptance', $ravSha, $pavOut);
            self::assertSame('NOT_PASS', $failedReport['pav_integrity_status']);
            self::assertTrue($failedReport['evidence_written']);
        } finally {
            putenv($prevPackagist === false ? 'COMPOSER_REPO_PACKAGIST' : 'COMPOSER_REPO_PACKAGIST=' . $prevPackagist);
            ReleaseArtifactPolicy::removeDirectory($work);
        }
    }

    /**
     * @return array<string, string>
     */
    private function fixtureFiles(): array
    {
        return [
            'composer.json' => "{\"name\":\"maatify/php-settings\"}\n",
            'README.md' => "# Settings\n",
            'LICENSE' => "Proprietary\n",
            'CHANGELOG.md' => "# Changelog\n\n## [1.0.0-rc.1]\n",
            'SECURITY.md' => "# Security Policy\n",
            'SETTINGS_PACKAGE_REFERENCE.md' => "# Reference\n",
            'llms.txt' => "# maatify/php-settings\n",
            'docs/guides/USAGE_GUIDE.md' => "# Guide\n",
            'schema/settings.sql' => "CREATE TABLE maa_settings_settings (id INT);\n",
            'src/Marker.php' => "<?php\n",
        ];
    }

    /**
     * Builds a complete retained RAV mechanical JSON payload matching ReleaseArtifactVerifier output.
     *
     * @param array<string, string>|null $files
     * @return array{
     *     evidence_kind: string,
     *     package: string,
     *     target: string,
     *     candidate_sha: string,
     *     candidate_tree_sha: string,
     *     mechanical_status: string,
     *     obligations: array<string, array{mechanical_status: string}>,
     *     release_facing_hashes: array<string, array{candidate_sha256: string, git_archive_sha256: string, composer_archive_sha256: string}>,
     *     archives: array{
     *         git: array{archive_sha256: string, file_count: int, file_hashes: array<string, string>},
     *         composer: array{archive_sha256: string, file_count: int, file_hashes: array<string, string>}
     *     }
     * }
     */
    private function buildCompleteRavPayload(?array $files = null): array
    {
        $files ??= $this->fixtureFiles();
        $hashes = [];
        foreach ($files as $rel => $content) {
            $hashes[$rel] = hash('sha256', $content);
        }
        ksort($hashes, SORT_STRING);

        $obligations = [];
        foreach (ReleaseArtifactPolicy::MECHANICAL_OBLIGATIONS as $id) {
            $obligations[$id] = ['mechanical_status' => 'PASS'];
        }

        $releaseFacing = [];
        foreach (ReleaseArtifactPolicy::RELEASE_FACING_FILES as $rf) {
            $digest = $hashes[$rf];
            $releaseFacing[$rf] = [
                'candidate_sha256' => $digest,
                'git_archive_sha256' => $digest,
                'composer_archive_sha256' => $digest,
            ];
        }

        return [
            'evidence_kind' => 'CENTRAL_RAV_MECHANICAL',
            'package' => 'maatify/php-settings',
            'target' => '1.0.0-rc.1',
            'candidate_sha' => self::QUALIFIED_SHA,
            'candidate_tree_sha' => self::CANDIDATE_TREE_SHA,
            'mechanical_status' => 'PASS',
            'obligations' => $obligations,
            'release_facing_hashes' => $releaseFacing,
            'archives' => [
                'git' => [
                    'archive_sha256' => hash('sha256', 'git-archive-tar'),
                    'file_count' => count($hashes),
                    'file_hashes' => $hashes,
                ],
                'composer' => [
                    'archive_sha256' => hash('sha256', 'composer-archive-tar'),
                    'file_count' => count($hashes),
                    'file_hashes' => $hashes,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeJsonAndHash(string $path, array $payload): string
    {
        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $digest = hash_file('sha256', $path);
        self::assertIsString($digest);

        return $digest;
    }
}

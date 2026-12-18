<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Tooling;

use Maatify\Settings\Tooling\PublishedArtifactVerifier;
use Maatify\Settings\Tooling\ReleaseArtifactPolicy;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PublishedArtifactVerifier.php';

/**
 * Positive and negative fixture-based unit tests for Published Artifact Verification (PAV)
 * guards (CI_WORKFLOW_STANDARD 10.2.0 §2.6, COMPOSER_PACKAGE_STANDARD 11.0.0 §26).
 *
 * Tests all fail-closed guards with controlled local fixtures without performing any
 * publication or claiming PAV PASS for an unpublished version.
 */
final class PublishedArtifactVerifierTest extends TestCase
{
    private const QUALIFIED_SHA = '19176d83a9d4c42c3617a1f32c0c067854947207';

    public function testValidateInputsRejectsMissingOrMismatchedRavEvidenceAndMissingLeadRef(): void
    {
        $work = ReleaseArtifactPolicy::createTempDir('maatify-pav-test-');

        try {
            $verifier = new PublishedArtifactVerifier();
            $ravPath = $work . '/rav.json';

            // Missing file
            $missing = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'PR#99-review');
            self::assertFalse($missing['ok']);

            // Valid RAV JSON
            $validPayload = [
                'evidence_kind' => 'CENTRAL_RAV_MECHANICAL',
                'package' => 'maatify/php-settings',
                'target' => '1.0.0-rc.1',
                'candidate_sha' => self::QUALIFIED_SHA,
                'mechanical_status' => 'PASS',
                'archives' => [
                    'git' => [
                        'file_hashes' => [
                            'README.md' => hash('sha256', 'readme'),
                        ],
                    ],
                ],
            ];
            file_put_contents($ravPath, json_encode($validPayload, JSON_THROW_ON_ERROR));

            // Positive
            $ok = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'https://github.com/Maatify-ltd/php-settings/issues/7#issuecomment-1');
            self::assertTrue($ok['ok'], implode("\n", $ok['errors']));

            // Missing Lead acceptance ref
            $noLead = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, '   ');
            self::assertFalse($noLead['ok']);

            // Target mismatch
            $wrongTarget = $verifier->validateInputsAndRavEvidence('1.0.0-rc.2', self::QUALIFIED_SHA, $ravPath, 'ref');
            self::assertFalse($wrongTarget['ok']);

            // SHA mismatch
            $wrongSha = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', str_repeat('a', 40), $ravPath, 'ref');
            self::assertFalse($wrongSha['ok']);

            // Failed RAV mechanical status
            $failedPayload = $validPayload;
            $failedPayload['mechanical_status'] = 'FAIL';
            file_put_contents($ravPath, json_encode($failedPayload, JSON_THROW_ON_ERROR));
            $failedRav = $verifier->validateInputsAndRavEvidence('1.0.0-rc.1', self::QUALIFIED_SHA, $ravPath, 'ref');
            self::assertFalse($failedRav['ok']);
        } finally {
            ReleaseArtifactPolicy::removeDirectory($work);
        }
    }

    public function testChannelMetadataRequiresDistAndExactQualifiedSha(): void
    {
        $verifier = new PublishedArtifactVerifier();

        // Positive: Packagist + GitHub dist matching qualified SHA
        $good = $verifier->evaluateChannelMetadata([
            'name' => 'maatify/php-settings',
            'dist' => [
                'type' => 'zip',
                'url' => 'https://api.github.com/repos/Maatify-ltd/php-settings/zipball/' . self::QUALIFIED_SHA,
                'reference' => self::QUALIFIED_SHA,
            ],
            'source' => [
                'type' => 'git',
                'url' => 'https://github.com/Maatify-ltd/php-settings.git',
                'reference' => self::QUALIFIED_SHA,
            ],
        ], '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertTrue($good['ok'], implode("\n", $good['errors']));

        // Negative: source-only (no dist exposed) MUST fail closed
        $sourceOnly = $verifier->evaluateChannelMetadata([
            'name' => 'maatify/php-settings',
            'source' => [
                'type' => 'git',
                'url' => 'https://github.com/Maatify-ltd/php-settings.git',
                'reference' => self::QUALIFIED_SHA,
            ],
        ], '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertFalse($sourceOnly['ok']);
        self::assertStringContainsString('source-only', implode("\n", $sourceOnly['errors']));

        // Negative: dist.reference mismatch
        $wrongRef = $verifier->evaluateChannelMetadata([
            'name' => 'maatify/php-settings',
            'dist' => [
                'type' => 'zip',
                'url' => 'https://api.github.com/repos/Maatify-ltd/php-settings/zipball/other',
                'reference' => str_repeat('b', 40),
            ],
        ], '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertFalse($wrongRef['ok']);
    }

    public function testInstalledMetadataProvesDistModeAndRejectsSourceFallback(): void
    {
        $verifier = new PublishedArtifactVerifier();

        $validInstalled = [
            'packages' => [
                [
                    'name' => 'maatify/php-settings',
                    'version' => '1.0.0-rc.1',
                    'installation-source' => 'dist',
                    'dist' => [
                        'type' => 'zip',
                        'url' => 'https://api.github.com/repos/Maatify-ltd/php-settings/zipball/' . self::QUALIFIED_SHA,
                        'reference' => self::QUALIFIED_SHA,
                    ],
                    'source' => [
                        'type' => 'git',
                        'url' => 'https://github.com/Maatify-ltd/php-settings.git',
                        'reference' => self::QUALIFIED_SHA,
                    ],
                ],
            ],
        ];
        $pass = $verifier->evaluateInstalledMetadata($validInstalled, '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertTrue($pass['ok'], implode("\n", $pass['errors']));
        self::assertSame('dist', $pass['details']['observed_installation_source']);

        // Negative: fallback to source MUST fail closed even if SHA matches
        $sourceFallback = $validInstalled;
        $sourceFallback['packages'][0]['installation-source'] = 'source';
        $fallbackResult = $verifier->evaluateInstalledMetadata($sourceFallback, '1.0.0-rc.1', self::QUALIFIED_SHA);
        self::assertFalse($fallbackResult['ok']);
        self::assertStringContainsString('expected "dist"', implode("\n", $fallbackResult['errors']));

        // Negative: missing installation-source MUST fail closed
        $missingMode = $validInstalled;
        unset($missingMode['packages'][0]['installation-source']);
        self::assertFalse($verifier->evaluateInstalledMetadata($missingMode, '1.0.0-rc.1', self::QUALIFIED_SHA)['ok']);

        // Negative: wrong version installed
        $wrongVersion = $validInstalled;
        $wrongVersion['packages'][0]['version'] = '1.0.0-rc.2';
        self::assertFalse($verifier->evaluateInstalledMetadata($wrongVersion, '1.0.0-rc.1', self::QUALIFIED_SHA)['ok']);

        // Negative: wrong dist.reference
        $wrongDistRef = $validInstalled;
        $wrongDistRef['packages'][0]['dist']['reference'] = str_repeat('c', 40);
        self::assertFalse($verifier->evaluateInstalledMetadata($wrongDistRef, '1.0.0-rc.1', self::QUALIFIED_SHA)['ok']);
    }

    public function testInstalledTreeChecksExactCorrespondenceRequiredFilesAndProhibitedAbsence(): void
    {
        $work = ReleaseArtifactPolicy::createTempDir('maatify-pav-tree-');

        try {
            $installedDir = $work . '/installed';
            mkdir($installedDir . '/docs/guides', 0700, true);
            mkdir($installedDir . '/schema', 0700, true);
            mkdir($installedDir . '/src', 0700, true);

            $files = [
                'composer.json' => "{\"name\":\"maatify/php-settings\"}\n",
                'README.md' => "# Settings\n",
                'LICENSE' => "Proprietary\n",
                'CHANGELOG.md' => "# Changelog\n\n## [1.0.0-rc.1]\n",
                'SECURITY.md' => "# Security Policy\n",
                'SETTINGS_PACKAGE_REFERENCE.md' => "# Reference\n",
                'llms.txt' => "# maatify/php-settings\n",
                'docs/guides/USAGE_GUIDE.md' => "# Guide\n",
                'schema/settings.sql' => "CREATE TABLE t (id INT);\n",
                'src/Marker.php' => "<?php\n",
            ];

            $expectedHashes = [];
            foreach ($files as $rel => $content) {
                file_put_contents($installedDir . '/' . $rel, $content);
                $expectedHashes[$rel] = hash('sha256', $content);
            }
            ksort($expectedHashes, SORT_STRING);

            $verifier = new PublishedArtifactVerifier();

            // Positive: exact match
            $pass = $verifier->evaluateInstalledTree($installedDir, $expectedHashes);
            self::assertTrue($pass['ok'], implode("\n", $pass['errors']));
            self::assertTrue($pass['details']['prohibited_paths_absent']);

            // Negative 1: tampered file content
            file_put_contents($installedDir . '/README.md', "# Tampered\n");
            $tampered = $verifier->evaluateInstalledTree($installedDir, $expectedHashes);
            self::assertFalse($tampered['ok']);
            self::assertStringContainsString('SHA-256 does not match', implode("\n", $tampered['errors']));
            file_put_contents($installedDir . '/README.md', $files['README.md']);

            // Negative 2: prohibited governance asset leaked into installed dist
            file_put_contents($installedDir . '/AGENTS.md', "# Internal\n");
            $leaked = $verifier->evaluateInstalledTree($installedDir, $expectedHashes);
            self::assertFalse($leaked['ok']);
            self::assertStringContainsString('prohibited path "AGENTS.md"', implode("\n", $leaked['errors']));
            unlink($installedDir . '/AGENTS.md');

            // Negative 3: missing required file
            unlink($installedDir . '/llms.txt');
            $missingReq = $verifier->evaluateInstalledTree($installedDir, $expectedHashes);
            self::assertFalse($missingReq['ok']);
            self::assertStringContainsString('missing required file "llms.txt"', implode("\n", $missingReq['errors']));
        } finally {
            ReleaseArtifactPolicy::removeDirectory($work);
        }
    }
}

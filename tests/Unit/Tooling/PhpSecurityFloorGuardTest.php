<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Tooling;

use Maatify\Settings\Tests\Support\ProcessRunner;
use Maatify\Settings\Tooling\PhpSecurityFloorGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PhpSecurityFloorGuard.php';

/**
 * Positive and negative verification of the vendor-independent PHP runtime
 * security guard against the locally pinned std-php-runtime-security 1.0.0
 * floors and reviewed PHP 8.6.1 branch evidence.
 */
final class PhpSecurityFloorGuardTest extends TestCase
{
    private PhpSecurityFloorGuard $guard;
    private string $repoRoot;

    protected function setUp(): void
    {
        $this->guard = new PhpSecurityFloorGuard();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    /** @return array<string, array{string, int, string}> */
    public static function acceptedVersions(): array
    {
        return [
            '8.4 exact floor' => ['8.4.28', 80428, 'canonical floor 8.4.28'],
            '8.4 above floor' => ['8.4.29', 80429, 'canonical floor 8.4.28'],
            '8.5 exact floor' => ['8.5.13', 80513, 'canonical floor 8.5.13'],
            '8.5 above floor' => ['8.5.14', 80514, 'canonical floor 8.5.13'],
            '8.6 exact reviewed patch' => ['8.6.1', 80601, 'reviewed official branch evidence for exact patch 8.6.1'],
        ];
    }

    #[DataProvider('acceptedVersions')]
    public function testAcceptedVersionsPassAndReportPolicyIdentity(string $version, int $versionId, string $expectedBasis): void
    {
        $result = $this->guard->evaluate($version, $versionId, $this->repoRoot);
        $output = implode("\n", $result['lines']);

        self::assertTrue($result['ok'], (string) $result['error']);
        self::assertNull($result['error']);
        self::assertStringContainsString('Installed PHP ' . $version . ' (PHP_VERSION_ID ' . $versionId . ')', $output);
        self::assertStringContainsString('std-php-runtime-security 1.0.0', $output);
        self::assertStringContainsString('8e44983ec6bdb63f53769f79ce137a1c530cad61', $output);
        self::assertStringContainsString($expectedBasis, $output);
        self::assertStringContainsString('Outcome: PASS', $output);
    }

    /** @return array<string, array{string, int, string}> */
    public static function rejectedVersions(): array
    {
        return [
            '8.4 below floor' => ['8.4.27', 80427, 'below the canonical security patch floor 8.4.28'],
            '8.4 zero patch' => ['8.4.0', 80400, 'below the canonical security patch floor 8.4.28'],
            '8.5 below floor' => ['8.5.12', 80512, 'below the canonical security patch floor 8.5.13'],
            '8.5 zero patch' => ['8.5.0', 80500, 'below the canonical security patch floor 8.5.13'],
            'prerelease dev' => ['8.4.28-dev', 80428, 'prerelease or non-canonical'],
            'prerelease RC' => ['8.5.13RC1', 80513, 'prerelease or non-canonical'],
            'prerelease alpha' => ['8.6.1alpha1', 80601, 'prerelease or non-canonical'],
            'PHP_VERSION and PHP_VERSION_ID mismatch' => ['8.4.28', 80427, 'does not match PHP_VERSION_ID'],
            'below technical minimum / unsupported package minor 8.3' => ['8.3.37', 80337, 'below the package technical minimum PHP 8.4 (unsupported minor)'],
            'future minor without basis 8.7' => ['8.7.0', 80700, 'no canonical security floor'],
            '8.6 superseded patch 8.6.0' => ['8.6.0', 80600, 'does not match the exact reviewed PHP 8.6 evidence patch 8.6.1'],
            '8.6 unreviewed newer patch 8.6.2' => ['8.6.2', 80602, 'does not match the exact reviewed PHP 8.6 evidence patch 8.6.1'],
        ];
    }

    #[DataProvider('rejectedVersions')]
    public function testRejectedVersionsFailClosed(string $version, int $versionId, string $expectedError): void
    {
        $result = $this->guard->evaluate($version, $versionId, $this->repoRoot);
        $output = implode("\n", $result['lines']);

        self::assertFalse($result['ok']);
        self::assertNotNull($result['error']);
        self::assertStringContainsString($expectedError, $result['error']);
        self::assertStringContainsString('Outcome: FAIL', $output);
    }

    public function testPhp86FailsClosedWhenEvidenceFileIsMissing(): void
    {
        $missing = sys_get_temp_dir() . '/maatify-missing-php-8.6-' . bin2hex(random_bytes(6)) . '.json';
        $result = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $missing);

        self::assertFalse($result['ok']);
        self::assertNotNull($result['error']);
        self::assertStringContainsString('missing', $result['error']);
    }

    public function testPhp86FailsClosedWhenEvidenceFileIsCorruptOrMismatched(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-');
        self::assertIsString($tmp);

        try {
            file_put_contents($tmp, '{not valid json');
            $corrupt = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($corrupt['ok']);
            self::assertStringContainsString('SHA-256 mismatch', (string) $corrupt['error']);

            $mismatched = json_encode([
                'reviewed_on' => '2026-12-18',
                'php_version' => '8.6.1',
                'release_date' => '2026-12-17',
                'advisory_count' => 1,
                'range_count' => 1,
                'advisories' => [
                    ['ghsa_id' => 'GHSA-test-0000-0001', 'published_at' => '2026-12-18T00:00:00Z', 'ranges' => ['< 8.6.2']],
                ],
            ], JSON_THROW_ON_ERROR);
            file_put_contents($tmp, $mismatched);

            $advisoryHit = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($advisoryHit['ok']);
            self::assertStringContainsString('SHA-256 mismatch', (string) $advisoryHit['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testPhp86FailsClosedOnStructurallyValidEmptyEvidence(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-empty-');
        self::assertIsString($tmp);

        try {
            $empty = json_encode([
                'reviewed_on' => '2026-12-18',
                'php_version' => '8.6.1',
                'release_date' => '2026-12-17',
                'advisory_count' => 0,
                'range_count' => 0,
                'advisories' => [],
            ], JSON_THROW_ON_ERROR);
            file_put_contents($tmp, $empty);

            $result = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($result['ok'], 'A structurally valid empty evidence file must be rejected.');
            self::assertStringContainsString('SHA-256 mismatch', (string) $result['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testPhp86FailsClosedWhenAdvisoryDeletedAndCountersReconciled(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-trunc-');
        self::assertIsString($tmp);

        try {
            $raw = file_get_contents($this->repoRoot . '/docs/verification/php-8.6-security.json');
            self::assertIsString($raw);
            /** @var array{advisories: list<array{ranges: list<string>}>, advisory_count: int, range_count: int} $data */
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            $removed = array_pop($data['advisories']);
            self::assertIsArray($removed);
            $data['advisory_count'] = count($data['advisories']);
            $data['range_count'] -= count($removed['ranges']);

            file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR));

            $result = $this->guard->evaluate('8.6.1', 80601, $this->repoRoot, $tmp);
            self::assertFalse($result['ok'], 'Deleting an advisory and reconciling counts must be rejected.');
            self::assertStringContainsString('SHA-256 mismatch', (string) $result['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testPhp86FailsClosedWhenEvidenceVersionSubstitutedTo862(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'maatify-php86-sub-');
        self::assertIsString($tmp);

        try {
            $raw = file_get_contents($this->repoRoot . '/docs/verification/php-8.6-security.json');
            self::assertIsString($raw);
            $substituted = str_replace('"php_version": "8.6.1"', '"php_version": "8.6.2"', $raw);
            self::assertNotSame($raw, $substituted);
            file_put_contents($tmp, $substituted);

            $result = $this->guard->evaluate('8.6.2', 80602, $this->repoRoot, $tmp);
            self::assertFalse($result['ok'], 'Substituting php_version to 8.6.2 in the evidence file must be rejected.');
            self::assertStringContainsString('8.6.1', (string) $result['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testRangeEvaluationIsSemanticAndFailsClosedWithoutShortCircuitingMalformedTerms(): void
    {
        // Comparator AND semantics: >= 8.6.0, < 8.6.1 covers 8.6.0, excludes 8.6.1.
        self::assertTrue(PhpSecurityFloorGuard::rangeCoversVersion('>= 8.6.0, < 8.6.1', '8.6.0'));
        self::assertFalse(PhpSecurityFloorGuard::rangeCoversVersion('>= 8.6.0, < 8.6.1', '8.6.1'));

        // Covers 8.6.1 even though the literal text "8.6" does not appear anywhere in the range.
        self::assertTrue(PhpSecurityFloorGuard::rangeCoversVersion('>= 8.0.0, < 9.0.0', '8.6.1'));
        $wideHit = PhpSecurityFloorGuard::findAffectingAdvisory(
            [['ghsa_id' => 'GHSA-wide-range', 'ranges' => ['>= 8.0.0, < 9.0.0']]],
            '8.6.1',
        );
        self::assertSame(['ghsa_id' => 'GHSA-wide-range', 'range' => '>= 8.0.0, < 9.0.0', 'unparsable' => false], $wideHit);

        // Historical inclusive-interval list OR semantics.
        self::assertTrue(PhpSecurityFloorGuard::rangeCoversVersion('7.3.27 - 7.3.33, 8.6.0 - 8.6.2', '8.6.1'));
        self::assertFalse(PhpSecurityFloorGuard::rangeCoversVersion('7.3.27 - 7.3.33, 8.3.0 - 8.3.7', '8.6.1'));

        // Fail closed (null) on malformed or mixed-grammar ranges even when the first comparator excludes 8.6.1.
        self::assertNull(PhpSecurityFloorGuard::rangeCoversVersion('< 8.5.0, garbage', '8.6.1'));
        self::assertNull(PhpSecurityFloorGuard::rangeCoversVersion('< 8.5.0, 8.0.0 - 8.1.0', '8.6.1'));
        self::assertNull(PhpSecurityFloorGuard::rangeCoversVersion('', '8.6.1'));

        $unparsableHit = PhpSecurityFloorGuard::findAffectingAdvisory(
            [['ghsa_id' => 'GHSA-malformed', 'ranges' => ['< 8.5.0, garbage']]],
            '8.6.1',
        );
        self::assertSame(['ghsa_id' => 'GHSA-malformed', 'range' => '< 8.5.0, garbage', 'unparsable' => true], $unparsableHit);
    }

    public function testAllActualEvidenceRangesParseCleanlyAndNoneCover861While860IsCovered(): void
    {
        $raw = file_get_contents($this->repoRoot . '/docs/verification/php-8.6-security.json');
        self::assertIsString($raw);
        /** @var array{advisories: list<array{ghsa_id: string, ranges: list<string>}>, advisory_count: int, range_count: int} $data */
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        self::assertCount($data['advisory_count'], $data['advisories']);

        $parsed = 0;
        foreach ($data['advisories'] as $entry) {
            foreach ($entry['ranges'] as $range) {
                $covers = PhpSecurityFloorGuard::rangeCoversVersion($range, '8.6.1');
                self::assertFalse($covers, sprintf('Advisory %s range "%s" must parse cleanly and not cover 8.6.1.', $entry['ghsa_id'], $range));
                $parsed++;
            }
        }
        self::assertSame($data['range_count'], $parsed);
        self::assertNull(PhpSecurityFloorGuard::findAffectingAdvisory($data['advisories'], '8.6.1'));

        $hit860 = PhpSecurityFloorGuard::findAffectingAdvisory($data['advisories'], '8.6.0');
        self::assertNotNull($hit860);
        self::assertFalse($hit860['unparsable']);
    }

    public function testCliScriptRunsWithoutVendorAndPassesOnQualifiedInterpreter(): void
    {
        $fixture = sys_get_temp_dir() . '/maatify-php-floor-vendorless-' . bin2hex(random_bytes(6));
        $files = [
            'scripts/verify-php-floor.php',
            'scripts/lib/PhpSecurityFloorGuard.php',
            'docs/php-engineering-standards/STANDARDS_MANIFEST.md',
            'docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md',
            'docs/verification/php-8.6-security.json',
        ];

        try {
            foreach ($files as $relative) {
                $target = $fixture . '/' . $relative;
                $dir = dirname($target);
                if (!is_dir($dir)) {
                    mkdir($dir, 0777, true);
                }
                self::assertTrue(copy($this->repoRoot . '/' . $relative, $target), 'Failed to copy ' . $relative);
            }

            self::assertDirectoryDoesNotExist($fixture . '/vendor');
            self::assertFileDoesNotExist($fixture . '/composer.json');

            $result = ProcessRunner::run([PHP_BINARY, $fixture . '/scripts/verify-php-floor.php'], $fixture, []);

            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertStringContainsString('Installed PHP ' . PHP_VERSION, $result['stdout']);
            self::assertStringContainsString('std-php-runtime-security 1.0.0', $result['stdout']);
            self::assertStringContainsString('8e44983ec6bdb63f53769f79ce137a1c530cad61', $result['stdout']);
            self::assertStringContainsString('Outcome: PASS', $result['stdout']);
        } finally {
            self::removeDirectory($fixture);
        }
    }

    private static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo) {
                if ($entry->isDir()) {
                    @rmdir($entry->getPathname());
                } else {
                    @unlink($entry->getPathname());
                }
            }
        }
        @rmdir($path);
    }
}

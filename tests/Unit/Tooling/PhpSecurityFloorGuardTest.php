<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Tooling;

use Maatify\Settings\Tooling\PhpSecurityFloorGuard;
use Maatify\Settings\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PhpSecurityFloorGuard.php';

/**
 * Positive and negative verification of the vendor-independent PHP runtime
 * security guard against the locally pinned std-php-runtime-security 1.0.0
 * floors and reviewed PHP 8.6.0 branch evidence.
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
            '8.6 exact reviewed patch' => ['8.6.0', 80600, 'reviewed official branch evidence for exact patch 8.6.0'],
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
            'prerelease alpha' => ['8.6.0alpha1', 80600, 'prerelease or non-canonical'],
            'PHP_VERSION and PHP_VERSION_ID mismatch' => ['8.4.28', 80427, 'does not match PHP_VERSION_ID'],
            'EOL branch 8.3' => ['8.3.37', 80337, 'EOL or unsupported branch'],
            'future minor without basis 8.7' => ['8.7.0', 80700, 'no canonical security floor'],
            '8.6 unreviewed newer patch 8.6.1' => ['8.6.1', 80601, 'does not match the exact reviewed PHP 8.6 evidence patch 8.6.0'],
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
        $result = $this->guard->evaluate('8.6.0', 80600, $this->repoRoot, $missing);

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
            $corrupt = $this->guard->evaluate('8.6.0', 80600, $this->repoRoot, $tmp);
            self::assertFalse($corrupt['ok']);
            self::assertStringContainsString('invalid JSON', (string) $corrupt['error']);

            $mismatched = json_encode([
                'reviewed_on' => '2026-12-17',
                'php_version' => '8.6.0',
                'release_date' => '2026-11-19',
                'advisory_count' => 1,
                'range_count' => 1,
                'advisories' => [
                    ['ghsa_id' => 'GHSA-test-0000-0001', 'published_at' => '2026-12-17T00:00:00Z', 'ranges' => ['< 8.6.1']],
                ],
            ], JSON_THROW_ON_ERROR);
            file_put_contents($tmp, $mismatched);

            $advisoryHit = $this->guard->evaluate('8.6.0', 80600, $this->repoRoot, $tmp);
            self::assertFalse($advisoryHit['ok']);
            self::assertStringContainsString('references 8.6', (string) $advisoryHit['error']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testCliScriptRunsWithoutVendorAndPassesOnQualifiedInterpreter(): void
    {
        $result = ProcessRunner::run([PHP_BINARY, $this->repoRoot . '/scripts/verify-php-floor.php'], $this->repoRoot, []);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('Installed PHP ' . PHP_VERSION, $result['stdout']);
        self::assertStringContainsString('std-php-runtime-security 1.0.0', $result['stdout']);
        self::assertStringContainsString('8e44983ec6bdb63f53769f79ce137a1c530cad61', $result['stdout']);
        self::assertStringContainsString('Outcome: PASS', $result['stdout']);
    }
}

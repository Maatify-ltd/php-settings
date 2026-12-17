<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration;

use Maatify\Settings\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Settings\Tests\Support\ProcessRunner;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The Consumer Verification Harness drops the package table, so it carries its
 * own guard. Runs the real harness script against the real database with an
 * identity that is not provably disposable and proves it is refused and the
 * existing data is untouched.
 */
final class ConsumerHarnessProtectionTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        $this->pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
        $this->pdo->exec('CREATE TABLE `maa_settings_settings` (`id` INT PRIMARY KEY)');
        $this->pdo->exec('INSERT INTO `maa_settings_settings` (`id`) VALUES (7)');
    }

    protected function tearDown(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function foreignIdentities(): array
    {
        return [
            'wrong run token' => [['SETTINGS_INTEGRATION_RUN_TOKEN' => 'fedcba9876543210'], 'run marker database is absent'],
            'malformed run token' => [['SETTINGS_INTEGRATION_RUN_TOKEN' => 'nope'], 'missing or malformed'],
            'other database' => [['SETTINGS_INTEGRATION_DB_DSN' => 'mysql:host=127.0.0.1;dbname=atharsphere_main_db_test'], 'not settings_integration'],
            'non-loopback host' => [['SETTINGS_INTEGRATION_DB_DSN' => 'mysql:host=db.example.com;dbname=settings_integration'], 'not loopback'],
            'other user' => [['SETTINGS_INTEGRATION_DB_USER' => 'root'], 'not settings_it'],
        ];
    }

    /** @param array<string, string> $override */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignIdentities')]
    public function testTheHarnessRefusesAndLeavesTheDatabaseUntouched(array $override, string $expectedReason): void
    {
        $env = [];
        foreach (['PATH', 'HOME', 'SETTINGS_INTEGRATION_DB_DSN', 'SETTINGS_INTEGRATION_DB_USER', 'SETTINGS_INTEGRATION_DB_PASSWORD', 'SETTINGS_INTEGRATION_RUN_TOKEN'] as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $env[$name] = $value;
            }
        }
        $env = $override + $env;

        $result = ProcessRunner::run([PHP_BINARY, dirname(__DIR__) . '/Consumer/consumer.php'], dirname(__DIR__, 2), $env);
        $status = $result['status'];
        $stderr = $result['stderr'];

        self::assertSame(2, $status, $stderr);
        self::assertStringContainsString($expectedReason, $stderr);

        $stmt = $this->pdo->query('SELECT `id` FROM `maa_settings_settings`');
        self::assertNotFalse($stmt);
        self::assertEquals(7, $stmt->fetchColumn(), 'The existing table must be untouched');
    }
}

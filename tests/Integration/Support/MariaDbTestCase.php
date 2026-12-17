<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration\Support;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Base class for tests that run against the real MariaDB service provisioned
 * by `scripts/integration.sh`.
 *
 * The connection comes from Integration-scoped variables only
 * (`SETTINGS_INTEGRATION_DB_*`). A missing variable fails the test: there is
 * no silent skip. The connection is refused unless it is proven to be the
 * disposable instance of the current run (see DisposableDatabaseGuard), so the
 * DROP below can never reach a foreign database. The package schema (`schema/settings.sql`) is applied to a
 * fresh table for every test and dropped afterwards, so no package-owned
 * object survives a test.
 */
abstract class MariaDbTestCase extends TestCase
{
    protected PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        $this->pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
        $this->pdo->exec(self::schemaSql());
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }

        $this->pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
    }

    protected static function schemaSql(): string
    {
        $sql = file_get_contents(dirname(__DIR__, 3) . '/schema/settings.sql');
        if ($sql === false) {
            throw new RuntimeException('Cannot read schema/settings.sql');
        }

        return $sql;
    }

    protected function seed(string $key, string $value, string $type, bool $adminEditable, ?string $note = null): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`)'
            . ' VALUES (:k, :v, :t, :e, :n)',
        );
        $stmt->execute(['k' => $key, 'v' => $value, 't' => $type, 'e' => $adminEditable ? 1 : 0, 'n' => $note]);
    }
}

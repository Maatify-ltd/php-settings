<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration;

use Maatify\Settings\Tests\Integration\Support\MariaDbTestCase;
use PDOException;

/** Proves `schema/settings.sql` yields the contract the repositories rely on, on the real engine. */
final class SchemaContractTest extends MariaDbTestCase
{
    public function testTheTableCarriesTheTablePrefixAndTheDocumentedComment(): void
    {
        $stmt = $this->pdo->query(
            "SELECT TABLE_COMMENT, ENGINE, TABLE_COLLATION FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maa_settings_settings'",
        );
        self::assertNotFalse($stmt);
        $row = $stmt->fetch();

        self::assertIsArray($row);
        self::assertSame('Application runtime settings — maatify/php-settings', $row['TABLE_COMMENT']);
        self::assertSame('InnoDB', $row['ENGINE']);
        self::assertSame('utf8mb4_unicode_ci', $row['TABLE_COLLATION']);
    }

    public function testTheSchemaShipsNoSeedRows(): void
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM `maa_settings_settings`');
        self::assertNotFalse($stmt);

        self::assertEquals(0, $stmt->fetchColumn());
    }

    public function testSettingKeyIsUnique(): void
    {
        $this->seed('maintenance', '0', 'bool', true);

        $this->expectException(PDOException::class);
        $this->seed('maintenance', '1', 'bool', true);
    }

    public function testSettingKeyIsCaseInsensitiveUnderTheTableCollation(): void
    {
        $this->seed('maintenance', '0', 'bool', true);

        $this->expectException(PDOException::class);
        $this->seed('MAINTENANCE', '1', 'bool', true);
    }

    public function testDefaultsApplyWhenOnlyTheRequiredColumnsAreWritten(): void
    {
        $this->pdo->exec("INSERT INTO `maa_settings_settings` (`setting_key`, `value_type`) VALUES ('k', 'string')");

        $stmt = $this->pdo->query("SELECT `setting_value`, `is_admin_editable`, `admin_note`, `created_at` FROM `maa_settings_settings`");
        self::assertNotFalse($stmt);
        $row = $stmt->fetch();

        self::assertIsArray($row);
        self::assertSame('', $row['setting_value']);
        self::assertEquals(0, $row['is_admin_editable']);
        self::assertNull($row['admin_note']);
        self::assertNotNull($row['created_at']);
    }
}

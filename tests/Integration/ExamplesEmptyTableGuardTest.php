<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration;

use Maatify\Settings\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Settings\Tests\Support\ProcessRunner;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The database examples write sample rows, so each one refuses to run unless the settings table
 * is empty: a run against a development database must never replace or alter existing settings.
 * Example 03 additionally searches `example_`, where `_` is a `LIKE` single-character wildcard
 * that would also match a foreign key such as `exampleXother`.
 */
final class ExamplesEmptyTableGuardTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        $schema = file_get_contents(dirname(__DIR__, 2) . '/schema/settings.sql');
        self::assertIsString($schema);
        $this->pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
        $this->pdo->exec($schema);
    }

    protected function tearDown(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
    }

    /** @return array<string, array{string, string}> example file => existing foreign key */
    public static function databaseExamples(): array
    {
        return [
            '01 read values' => ['01-read-values.php', 'page_size'],
            '02 update values' => ['02-update-values.php', 'page_size'],
            '03 list and search' => ['03-list-and-search.php', 'exampleXother'],
            '04 custom type' => ['04-custom-type.php', 'page_size'],
        ];
    }

    #[DataProvider('databaseExamples')]
    public function testItRefusesANonEmptyTableAndLeavesItUntouched(string $example, string $existingKey): void
    {
        $insert = $this->pdo->prepare(
            "INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`)
             VALUES (:key, '100', 'int', 1, 'existing row that must survive')",
        );
        $insert->execute(['key' => $existingKey]);
        $before = $this->rows();

        $root = dirname(__DIR__, 2);
        $result = ProcessRunner::run([PHP_BINARY, $root . '/examples/' . $example], $root, [
            'PATH' => (string) getenv('PATH'),
            'HOME' => (string) getenv('HOME'),
            'SETTINGS_EXAMPLE_DSN' => (string) getenv('SETTINGS_INTEGRATION_DB_DSN'),
            'SETTINGS_EXAMPLE_USER' => (string) getenv('SETTINGS_INTEGRATION_DB_USER'),
            'SETTINGS_EXAMPLE_PASSWORD' => (string) getenv('SETTINGS_INTEGRATION_DB_PASSWORD'),
        ]);

        self::assertNotSame(0, $result['status']);
        self::assertStringContainsString('requires an empty settings table', $result['stderr']);
        self::assertSame($before, $this->rows(), 'The existing rows, ids and timestamps must be unchanged.');
    }

    /** @return array<array-key, mixed> */
    private function rows(): array
    {
        $statement = $this->pdo->query('SELECT * FROM `maa_settings_settings` ORDER BY `id`');
        self::assertNotFalse($statement);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}

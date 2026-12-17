<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration\Repository\Pdo;

use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Tests\Integration\Support\MariaDbTestCase;

final class PdoSettingCommandRepositoryTest extends MariaDbTestCase
{
    private PdoSettingCommandRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed('maintenance', '0', 'bool', true);

        $this->repository = new PdoSettingCommandRepository($this->pdo);
    }

    public function testUpdateValueSuccess(): void
    {
        $command = new UpdateSettingValueCommand('maintenance', '1');

        $result = $this->repository->updateValue($command);

        self::assertTrue($result);

        $stmt = $this->pdo->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => 'maintenance']);
        $value = $stmt->fetchColumn();

        self::assertSame('1', $value);
    }

    public function testUpdateValueNotFound(): void
    {
        $command = new UpdateSettingValueCommand('unknown_key', 'new_value');

        $result = $this->repository->updateValue($command);

        self::assertFalse($result);
    }

    public function testUpdateValueWithLongString(): void
    {
        $longValue = str_repeat('x', 255);
        $command = new UpdateSettingValueCommand('maintenance', $longValue);

        $result = $this->repository->updateValue($command);

        self::assertTrue($result);

        $stmt = $this->pdo->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => 'maintenance']);
        $value = $stmt->fetchColumn();

        self::assertSame($longValue, $value);
    }

    public function testUpdateValueWithSpecialCharacters(): void
    {
        $value = "special'chars\"quotes\\backslash";
        $command = new UpdateSettingValueCommand('maintenance', $value);

        $result = $this->repository->updateValue($command);

        self::assertTrue($result);

        $stmt = $this->pdo->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => 'maintenance']);
        $dbValue = $stmt->fetchColumn();

        self::assertSame($value, $dbValue);
    }

    public function testUpdateValueMultipleTimes(): void
    {
        $command1 = new UpdateSettingValueCommand('maintenance', '1');
        $result1 = $this->repository->updateValue($command1);
        self::assertTrue($result1);

        $command2 = new UpdateSettingValueCommand('maintenance', '0');
        $result2 = $this->repository->updateValue($command2);
        self::assertTrue($result2);

        $stmt = $this->pdo->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => 'maintenance']);
        $value = $stmt->fetchColumn();

        self::assertSame('0', $value);
    }

    public function testUpdateValueSameValueRowCountZero(): void
    {
        $command = new UpdateSettingValueCommand('maintenance', '0');
        $result = $this->repository->updateValue($command);

        self::assertTrue($result);
    }

    public function testUpdateValueWithMultibyteValueRoundTripsThroughUtf8mb4(): void
    {
        $value = 'مرحبا 🌍';
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', $value)));

        self::assertSame($value, $this->storedValue('maintenance'));
    }

    public function testUpdateValueRefreshesUpdatedAtOnTheRealEngine(): void
    {
        // Setting `updated_at` explicitly disables ON UPDATE for this statement, pinning the old value.
        $this->pdo->exec("UPDATE `maa_settings_settings` SET `updated_at` = '2000-01-01 00:00:00' WHERE `setting_key` = 'maintenance'");

        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', '1')));

        $updatedAt = $this->pdo->query("SELECT `updated_at` FROM `maa_settings_settings` WHERE `setting_key` = 'maintenance'");
        self::assertNotFalse($updatedAt);
        self::assertGreaterThan('2000-01-01 00:00:00', (string) $updatedAt->fetchColumn());
    }

    public function testUpdateValueRejectsAValueLongerThanTheColumn(): void
    {
        $this->expectException(\PDOException::class);

        $this->repository->updateValue(new UpdateSettingValueCommand('maintenance', str_repeat('x', 256)));
    }

    private function storedValue(string $key): string
    {
        $stmt = $this->pdo->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        self::assertIsString($value);

        return $value;
    }
}

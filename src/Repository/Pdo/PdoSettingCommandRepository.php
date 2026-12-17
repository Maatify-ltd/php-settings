<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository\Pdo;

use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\SettingCommandRepositoryInterface;
use PDO;

/**
 * MySQL/MariaDB implementation of {@see SettingCommandRepositoryInterface} over a caller-supplied
 * PDO connection and the `maa_settings_settings` table of `schema/settings.sql`.
 *
 * The connection must use `PDO::ERRMODE_EXCEPTION` for database failures to surface as exceptions.
 * The repository opens no transaction and does not close the connection; both stay with the caller.
 */
final class PdoSettingCommandRepository implements SettingCommandRepositoryInterface
{
    /**
     * @param PDO $pdo connection to the database that holds the settings table
     */
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Updates the stored value of the setting with the command's key.
     *
     * The key is matched through the key column's collation. The table's `updated_at` column is
     * refreshed by the database only when the value actually changes. Because MySQL/MariaDB report
     * zero affected rows for an identical value, a second query checks that the key exists, so an
     * unchanged value still returns true.
     *
     * @return bool true when the setting exists, false when no setting has that key
     *
     * @throws \PDOException when the database rejects the statement (for example a value longer than the 255 character column) and the connection uses exception error mode
     */
    public function updateValue(UpdateSettingValueCommand $command): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE `maa_settings_settings` SET `setting_value` = :setting_value WHERE `setting_key` = :setting_key',
        );
        $stmt->execute([
            'setting_key'   => $command->settingKey,
            'setting_value' => $command->settingValue,
        ]);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        $checkStmt = $this->pdo->prepare('SELECT COUNT(*) FROM `maa_settings_settings` WHERE `setting_key` = :setting_key');
        $checkStmt->execute(['setting_key' => $command->settingKey]);
        $exists = (int) $checkStmt->fetchColumn() > 0;

        return $exists;
    }
}

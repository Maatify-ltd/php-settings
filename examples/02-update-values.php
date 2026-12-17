<?php

declare(strict_types=1);

// Example 02 — change a setting through the Management API.
//
// Prerequisite: `schema/settings.sql` is installed in the database named by SETTINGS_EXAMPLE_DSN.
// This example requires an empty settings table: it inserts its own sample rows and refuses to run,
// writing nothing, when the table already holds rows, so existing settings are never replaced.

require __DIR__ . '/../vendor/autoload.php';

use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\Settings\Consumer\Service\SettingValueService;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;

/** @var int $multiStatementsAttr */
$multiStatementsAttr = constant('Pdo\\Mysql::ATTR_MULTI_STATEMENTS');

$pdo = new PDO(
    (string) getenv('SETTINGS_EXAMPLE_DSN'),
    (string) getenv('SETTINGS_EXAMPLE_USER'),
    (string) getenv('SETTINGS_EXAMPLE_PASSWORD'),
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        $multiStatementsAttr => false,
    ],
);

$existing = $pdo->query('SELECT COUNT(*) FROM `maa_settings_settings`');
if ($existing === false || (int) $existing->fetchColumn() !== 0) {
    fwrite(STDERR, 'Example 02 requires an empty settings table; use a fresh development database.' . PHP_EOL);
    exit(1);
}

$pdo->exec(
    "INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`) VALUES
        ('page_size', '20', 'int', 1, 'Rows per page'),
        ('system_id', '42', 'int', 0, 'Internal identifier')",
);

// Keep a reference to $commands so every write (success or throw) can be gated on lastSettlement()
// before issuing any further SQL on $pdo.
$queries = new PdoSettingQueryRepository($pdo);
$commands = new PdoSettingCommandRepository($pdo);
$admin = new SettingManagementService($commands, $queries);
$values = new SettingValueService($queries);

$requireConfirmedSettlement = static function (
    PdoSettingCommandRepository $commands,
    TransactionAttemptOperationOutcomeEnum $expectedOutcome,
    string $context,
): void {
    $settlement = $commands->lastSettlement();
    if (
        ! $settlement instanceof TransactionAttemptSettlementDTO
        || $settlement->operationOutcome !== $expectedOutcome
        || $settlement->hostAction !== TransactionAttemptHostActionEnum::None
    ) {
        fwrite(STDERR, 'Example 02 stopped before further SQL: unconfirmed settlement for ' . $context . PHP_EOL);
        exit(1);
    }
};

// Input -> Public Call -> Settlement Gate -> Result
$admin->updateValue(new UpdateSettingValueCommand('page_size', '50'));
$requireConfirmedSettlement($commands, TransactionAttemptOperationOutcomeEnum::Committed, 'page_size update');
echo 'page_size is now ' . $values->getInt('page_size') . PHP_EOL; // 50

// Boundary: every refusal leaves the stored value unchanged once confirmed by the settlement receipt.
$refusals = [
    'a value that violates the declared type' => new UpdateSettingValueCommand('page_size', 'many'),
    'a setting that is not editable' => new UpdateSettingValueCommand('system_id', '43'),
];
foreach ($refusals as $label => $command) {
    try {
        $admin->updateValue($command);
        fwrite(STDERR, 'Expected a refusal for ' . $label . PHP_EOL);
        exit(1);
    } catch (SettingsInvalidArgumentException $exception) {
        $requireConfirmedSettlement($commands, TransactionAttemptOperationOutcomeEnum::RolledBack, $label);
        echo 'refused (' . $label . '): ' . $exception->getMessage() . PHP_EOL;
    }
}

try {
    $admin->updateValue(new UpdateSettingValueCommand('no_such_key', '1'));
    exit(1);
} catch (SettingsNotFoundException $exception) {
    $requireConfirmedSettlement($commands, TransactionAttemptOperationOutcomeEnum::RolledBack, 'unknown key');
    echo 'refused (unknown key): ' . $exception->getMessage() . PHP_EOL;
}

if ($values->getInt('page_size') !== 50 || $values->getInt('system_id') !== 42) {
    fwrite(STDERR, 'Example 02 did not produce the documented results.' . PHP_EOL);
    exit(1);
}

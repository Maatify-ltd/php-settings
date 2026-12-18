<?php

declare(strict_types=1);

// Example 04 — add an application-specific value type with a custom type provider.
//
// Prerequisite: `schema/settings.sql` is installed in the database named by SETTINGS_EXAMPLE_DSN.
// This example requires an empty settings table: it inserts its own sample rows and refuses to run,
// writing nothing, when the table already holds rows, so existing settings are never replaced.

require __DIR__ . '/../vendor/autoload.php';

use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Management\Service\DefaultSettingValueTypeProvider;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Management\Service\SettingValueTypeProviderInterface;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;

/** Adds an `email` type and delegates every built-in type to the default provider. */
final class EmailAwareTypeProvider implements SettingValueTypeProviderInterface
{
    private readonly DefaultSettingValueTypeProvider $default;

    public function __construct()
    {
        $this->default = new DefaultSettingValueTypeProvider();
    }

    public function all(): array
    {
        return [...$this->default->all(), 'email'];
    }

    public function isValid(string $type): bool
    {
        return $type === 'email' || $this->default->isValid($type);
    }

    public function label(string $type): string
    {
        return $type === 'email' ? 'Email Address' : $this->default->label($type);
    }

    public function validate(string $value, string $type): void
    {
        if ($type === 'email') {
            if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                throw SettingsInvalidArgumentException::invalidValueForType($value, $this->label($type));
            }

            return;
        }

        $this->default->validate($value, $type);
    }
}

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
    fwrite(STDERR, 'Example 04 requires an empty settings table; use a fresh development database.' . PHP_EOL);
    exit(1);
}

// The `value_type` column is a free VARCHAR(16): a custom identifier is stored as it is.
$pdo->exec(
    "INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`) VALUES
        ('admin_email', 'ops@example.com', 'email', 1, 'Where alerts go'),
        ('page_size', '20', 'int', 1, 'Rows per page')",
);

// Keep a reference to $commands to gate every subsequent SQL call on lastSettlement().
$queries = new PdoSettingQueryRepository($pdo);
$commands = new PdoSettingCommandRepository($pdo);
$admin = new SettingManagementService($commands, $queries, new EmailAwareTypeProvider());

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
        fwrite(STDERR, 'Example 04 stopped before further SQL: unconfirmed settlement for ' . $context . PHP_EOL);
        exit(1);
    }
};

// Input -> Public Call -> Settlement Gate -> Result
$admin->updateValue(new UpdateSettingValueCommand('admin_email', 'alerts@example.com'));
$requireConfirmedSettlement($commands, TransactionAttemptOperationOutcomeEnum::Committed, 'admin_email update');
echo 'admin_email is now ' . $admin->getByKey('admin_email')->settingValue . PHP_EOL;

// Boundary: the custom rule and the built-in rules both apply; gate on settlement before further SQL.
foreach ([['admin_email', 'not-an-email'], ['page_size', 'abc']] as [$key, $value]) {
    try {
        $admin->updateValue(new UpdateSettingValueCommand($key, $value));
        fwrite(STDERR, 'Expected a refusal for ' . $key . PHP_EOL);
        exit(1);
    } catch (SettingsInvalidArgumentException $exception) {
        $requireConfirmedSettlement($commands, TransactionAttemptOperationOutcomeEnum::RolledBack, $key);
        echo 'refused: ' . $exception->getMessage() . PHP_EOL;
    }
}

if ($admin->getByKey('admin_email')->settingValue !== 'alerts@example.com' || $admin->getByKey('page_size')->settingValue !== '20') {
    fwrite(STDERR, 'Example 04 did not produce the documented results.' . PHP_EOL);
    exit(1);
}

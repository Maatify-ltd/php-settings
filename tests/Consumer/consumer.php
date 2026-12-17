<?php

declare(strict_types=1);

// Consumer Verification Harness workflow. Runs in a clean consumer project;
// only the Composer autoloader and the documented public API are used.

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\Settings\Consumer\Service\SettingValueService;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;
use Maatify\Settings\Testing\InMemorySettingValueService;

// Destructive-run guard. Deliberately self-contained (no autoload-dev, no test
// classes): the harness drops the package table, so it must first prove the
// connection is the disposable instance of this run created by
// scripts/with-integration-db.sh: loopback host, fixed database and user, and
// the per-run marker database `maatify_it_<token>`.
function refuse(string $reason): never
{
    fwrite(STDERR, 'Refusing to run the consumer harness: ' . $reason . '.' . PHP_EOL);
    exit(2);
}

$dsn = (string) getenv('SETTINGS_INTEGRATION_DB_DSN');
$user = (string) getenv('SETTINGS_INTEGRATION_DB_USER');
$token = (string) getenv('SETTINGS_INTEGRATION_RUN_TOKEN');

if (preg_match('/[:;]host=([^;]+)/', $dsn, $host) !== 1 || !in_array($host[1], ['127.0.0.1', '::1', 'localhost'], true)) {
    refuse('the DSN host is not loopback');
}
if (preg_match('/[:;]dbname=([^;]+)/', $dsn, $name) !== 1 || $name[1] !== 'settings_integration') {
    refuse('the DSN database is not settings_integration');
}
if ($user !== 'settings_it') {
    refuse('the user is not settings_it');
}
if (preg_match('/^[0-9a-f]{16}$/', $token) !== 1) {
    refuse('SETTINGS_INTEGRATION_RUN_TOKEN is missing or malformed');
}

/** @var int $multiStatementsAttr */
$multiStatementsAttr = constant('Pdo\\Mysql::ATTR_MULTI_STATEMENTS');

$pdo = new PDO(
    $dsn,
    $user,
    (string) getenv('SETTINGS_INTEGRATION_DB_PASSWORD'),
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        $multiStatementsAttr => false,
    ],
);

$marker = $pdo->query('SHOW DATABASES');
$databases = $marker === false ? [] : $marker->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('maatify_it_' . $token, $databases, true)) {
    refuse('the run marker database is absent, so this is not the disposable instance of this run');
}

// The harness runs from the consumer project root (see scripts/verify-consumer.sh).
require getcwd() . '/vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, 'Consumer harness failed: ' . $message . PHP_EOL);
        exit(1);
    }
}

// Production autoload only: the package's test namespace must not be reachable.
check(!class_exists('Maatify\\Settings\\Tests\\Integration\\Support\\MariaDbTestCase'), 'autoload-dev leaked into the consumer');

$schema = getcwd() . '/vendor/maatify/php-settings/schema/settings.sql';
check(is_file($schema), 'schema/settings.sql is not shipped in the installed artifact');

$pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
try {
    $pdo->exec((string) file_get_contents($schema));

    // The consumer owns its keys: it seeds its own rows.
    $pdo->exec("INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`)"
        . " VALUES ('maintenance', '0', 'bool', 1, 'Maintenance mode'), ('page_size', '20', 'int', 1, NULL), ('locked', 'x', 'string', 0, NULL)");

    $queryRepository = new PdoSettingQueryRepository($pdo);
    $commandRepository = new PdoSettingCommandRepository($pdo);
    $values = new SettingValueService($queryRepository);
    $admin = new SettingManagementService($commandRepository, $queryRepository);

    // Consumer read path.
    check($values->getBool('maintenance') === false, 'getBool maintenance');
    check($values->getInt('page_size') === 20, 'getInt page_size');
    check($values->getOrDefaultInt('missing', 7) === 7, 'getOrDefaultInt fallback');
    try {
        $values->getValue('missing');
        check(false, 'a missing key must throw');
    } catch (SettingsNotFoundException) {
        check($values->getOrDefault('missing', 'fallback') === 'fallback', 'getOrDefault fallback');
    }

    // Management write path: validated, persisted, observable through the consumer path, with settlement receipt.
    $admin->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
    check($values->getBool('maintenance') === true, 'update visible to the consumer read path');
    $settlement = $commandRepository->lastSettlement();
    check(
        $settlement instanceof TransactionAttemptSettlementDTO
        && $settlement->ownership === TransactionAttemptOwnershipEnum::Owned
        && $settlement->operationOutcome === TransactionAttemptOperationOutcomeEnum::Committed
        && $settlement->hostAction === TransactionAttemptHostActionEnum::None,
        'owned guarded write must publish committed settlement receipt',
    );

    // No-op write succeeds and leaves value intact.
    $admin->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
    check($values->getBool('maintenance') === true, 'no-op update preserves value');

    try {
        $admin->updateValue(new UpdateSettingValueCommand('missing', '1'));
        check(false, 'a missing key must be rejected on management update');
    } catch (SettingsNotFoundException) {
        // expected
    }

    try {
        $admin->updateValue(new UpdateSettingValueCommand('page_size', 'abc'));
        check(false, 'an invalid int must be rejected');
    } catch (SettingsInvalidArgumentException) {
        check($values->getInt('page_size') === 20, 'a rejected update must not change the stored value');
    }

    try {
        $admin->updateValue(new UpdateSettingValueCommand('locked', 'y'));
        check(false, 'a non-editable setting must be rejected');
    } catch (SettingsInvalidArgumentException) {
        check($values->getString('locked') === 'x', 'a non-editable setting must not change');
    }

    // Caller-owned outer transaction: guarded update joins via savepoint and stays pending until outer commit/rollback.
    $pdo->beginTransaction();
    $admin->updateValue(new UpdateSettingValueCommand('page_size', '30'));
    $joinedSettlement = $commandRepository->lastSettlement();
    check(
        $joinedSettlement instanceof TransactionAttemptSettlementDTO
        && $joinedSettlement->ownership === TransactionAttemptOwnershipEnum::HostSavepoint
        && $joinedSettlement->operationOutcome === TransactionAttemptOperationOutcomeEnum::PendingHost
        && $joinedSettlement->hostAction === TransactionAttemptHostActionEnum::None,
        'caller-owned guarded write must publish HostSavepoint pending receipt',
    );
    $pdo->rollBack();
    check($values->getInt('page_size') === 20, 'rolled back outer transaction must leave stored value unchanged');

    // Direct matched mutation write publishes MatchedMutationSettlementDTO.
    check($commandRepository->updateValue(new UpdateSettingValueCommand('page_size', '25')) === true, 'direct updateValue returns true');
    $directSettlement = $commandRepository->lastSettlement();
    check(
        $directSettlement instanceof MatchedMutationSettlementDTO
        && $directSettlement->disposition === MatchedMutationDispositionEnum::IdleConfirmed,
        'direct updateValue must publish IdleConfirmed matched mutation settlement',
    );
    check($commandRepository->updateValue(new UpdateSettingValueCommand('page_size', '20')) === true, 'restore page_size to 20');

    $page = $admin->list(1, 10, null, []);
    check($page['pagination']['total'] === 3 && $page['pagination']['filtered'] === 3, 'list counts');
    check($page['pagination']['page'] === 1 && $page['pagination']['per_page'] === 10, 'list page metadata');
    check($admin->list(1, 250, null, [])['pagination']['per_page'] === 250, 'positive perPage > 200 is not silently clamped');
    $beyond = $admin->list(5, 10, null, []);
    check($beyond['data'] === [] && $beyond['pagination']['page'] === 5 && $beyond['pagination']['total'] === 3, 'out-of-range page');
    check($admin->listAsKeyValue()['page_size'] === '20', 'listAsKeyValue');

    try {
        $admin->list(0, 10, null, []);
        check(false, 'page < 1 must be rejected');
    } catch (SettingsInvalidArgumentException) {
        // expected
    }

    // Actual storage failures must propagate and never fall back to defaults.
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    try {
        try {
            $values->getOrDefault('maintenance', 'fallback');
            check(false, 'non-exception PDO mode must not fall back to default');
        } catch (SettingsStorageException) {
            check($pdo->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_SILENT, 'repository must not mutate PDO error mode');
        }
    } finally {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    $pdo->exec('DROP TABLE `maa_settings_settings`');
    try {
        $values->getOrDefault('maintenance', 'fallback');
        check(false, 'database failure must not fall back to default');
    } catch (PDOException) {
        // expected: original PDOException propagates unchanged
    }

    // Shipped test double.
    check(InMemorySettingValueService::make(['page_size' => '5'])->getInt('page_size') === 5, 'in-memory double');
} finally {
    $pdo->exec('DROP TABLE IF EXISTS `maa_settings_settings`');
}

echo 'Consumer harness passed.' . PHP_EOL;

<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration\Management\Service;

use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsNotFoundException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Management\Service\DefaultSettingValueTypeProvider;
use Maatify\Settings\Management\Service\SettingManagementService;
use Maatify\Settings\Management\Service\SettingValueTypeProviderInterface;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;
use Maatify\Settings\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Settings\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PDOException;

/**
 * Real two-session MariaDB concurrency witnesses for {@see SettingManagementService::updateValue()}
 * backed by {@see PdoSettingCommandRepository}.
 */
final class SettingManagementServiceConcurrencyTest extends MariaDbTestCase
{
    public function testConcurrentEditabilityFlipBeforeLockIsObservedAndRejectsWrite(): void
    {
        $this->seed('feature_flag', '0', 'bool', true);

        $sessionB = IntegrationDatabase::connect();
        $commandRepo = new PdoSettingCommandRepository($this->pdo);
        $queryRepo = new PdoSettingQueryRepository($this->pdo);
        $service = new SettingManagementService($commandRepo, $queryRepo);

        // Session A previously observed editable=1 via query repo (stale read)
        self::assertTrue($service->getByKey('feature_flag')->isAdminEditable);

        // Session B flips is_admin_editable to 0 before Session A acquires the lock
        $sessionB->exec("UPDATE `maa_settings_settings` SET `is_admin_editable` = 0 WHERE `setting_key` = 'feature_flag'");

        try {
            $service->updateValue(new UpdateSettingValueCommand('feature_flag', '1'));
            self::fail('Expected SettingsInvalidArgumentException.');
        } catch (SettingsInvalidArgumentException $exception) {
            self::assertStringContainsString('not editable', $exception->getMessage());
            self::assertSame('0', $this->storedValue('feature_flag'));
            $settlement = $commandRepo->lastSettlement();
            self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
            self::assertSame(TransactionAttemptOperationOutcomeEnum::RolledBack, $settlement->operationOutcome);
            self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);
        }
    }

    public function testConcurrentTypeChangeBeforeLockIsObservedAndRejectsStaleValidation(): void
    {
        $this->seed('limit_value', 'hello', 'string', true);

        $sessionB = IntegrationDatabase::connect();
        $commandRepo = new PdoSettingCommandRepository($this->pdo);
        $queryRepo = new PdoSettingQueryRepository($this->pdo);
        $service = new SettingManagementService($commandRepo, $queryRepo);

        // Session B changes value_type from string to int before Session A locks
        $sessionB->exec("UPDATE `maa_settings_settings` SET `value_type` = 'int', `setting_value` = '10' WHERE `setting_key` = 'limit_value'");

        try {
            $service->updateValue(new UpdateSettingValueCommand('limit_value', 'not-an-int'));
            self::fail('Expected SettingsInvalidArgumentException.');
        } catch (SettingsInvalidArgumentException) {
            self::assertSame('10', $this->storedValue('limit_value'));
        }
    }

    public function testConcurrentDeleteAndRecreateBeforeLockAreObservedAccurately(): void
    {
        $this->seed('ephemeral', '1', 'int', true);

        $sessionB = IntegrationDatabase::connect();
        $commandRepo = new PdoSettingCommandRepository($this->pdo);
        $queryRepo = new PdoSettingQueryRepository($this->pdo);
        $service = new SettingManagementService($commandRepo, $queryRepo);

        // Case 1: Session B deletes the row
        $sessionB->exec("DELETE FROM `maa_settings_settings` WHERE `setting_key` = 'ephemeral'");

        try {
            $service->updateValue(new UpdateSettingValueCommand('ephemeral', '2'));
            self::fail('Expected SettingsNotFoundException.');
        } catch (SettingsNotFoundException) {
            // expected
        }

        // Case 2: Session B recreates the row as non-editable
        $sessionB->exec(
            "INSERT INTO `maa_settings_settings` (`setting_key`, `setting_value`, `value_type`, `is_admin_editable`)"
            . " VALUES ('ephemeral', '99', 'int', 0)",
        );

        try {
            $service->updateValue(new UpdateSettingValueCommand('ephemeral', '2'));
            self::fail('Expected SettingsInvalidArgumentException.');
        } catch (SettingsInvalidArgumentException) {
            self::assertSame('99', $this->storedValue('ephemeral'));
        }
    }

    public function testRowLockPreventsConcurrentMutationBetweenValidationAndWrite(): void
    {
        $this->seed('guarded_key', 'initial', 'string', true);

        $sessionB = IntegrationDatabase::connect();
        $sessionB->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $provider = new class ($sessionB) implements SettingValueTypeProviderInterface {
            public bool $lockWaitTimedOut = false;
            private DefaultSettingValueTypeProvider $inner;

            public function __construct(
                private readonly PDO $otherSession,
            ) {
                $this->inner = new DefaultSettingValueTypeProvider();
            }

            public function all(): array
            {
                return $this->inner->all();
            }

            public function isValid(string $type): bool
            {
                return $this->inner->isValid($type);
            }

            public function label(string $type): string
            {
                return $this->inner->label($type);
            }

            public function validate(string $value, string $type): void
            {
                $this->inner->validate($value, $type);

                // Deterministic lock barrier: Session A holds FOR UPDATE on this row right now.
                // Session B must block and hit innodb_lock_wait_timeout (driver code 1205).
                try {
                    $this->otherSession->exec(
                        "UPDATE `maa_settings_settings` SET `is_admin_editable` = 0, `value_type` = 'int' WHERE `setting_key` = 'guarded_key'",
                    );
                } catch (PDOException $exception) {
                    $driverCode = $exception->errorInfo[1] ?? null;
                    if ($driverCode === 1205) {
                        $this->lockWaitTimedOut = true;

                        return;
                    }

                    throw $exception;
                }
            }
        };

        $commandRepo = new PdoSettingCommandRepository($this->pdo);
        $queryRepo = new PdoSettingQueryRepository($this->pdo);
        $service = new SettingManagementService($commandRepo, $queryRepo, $provider);

        $service->updateValue(new UpdateSettingValueCommand('guarded_key', 'updated_safely'));

        self::assertTrue($provider->lockWaitTimedOut, 'Session B must be blocked by Session A FOR UPDATE lock during validation.');
        self::assertSame('updated_safely', $this->storedValue('guarded_key'));
        self::assertSame('string', $this->storedType('guarded_key'));
        self::assertSame(1, $this->storedEditable('guarded_key'));

        $settlement = $commandRepo->lastSettlement();
        self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
        self::assertSame(TransactionAttemptOperationOutcomeEnum::Committed, $settlement->operationOutcome);
        self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);
    }

    public function testGuardedCustomTypeWithExactCaseSensitivity(): void
    {
        $this->seed('custom_setting', 'ok', 'CustomType', true);

        $provider = new class implements SettingValueTypeProviderInterface {
            public function all(): array
            {
                return ['CustomType'];
            }

            public function isValid(string $type): bool
            {
                return $type === 'CustomType';
            }

            public function label(string $type): string
            {
                return 'Custom Type';
            }

            public function validate(string $value, string $type): void
            {
                if ($type !== 'CustomType' || ! str_starts_with($value, 'ok:')) {
                    throw SettingsInvalidArgumentException::invalidValueForType($value, $type);
                }
            }
        };

        $commandRepo = new PdoSettingCommandRepository($this->pdo);
        $service = new SettingManagementService($commandRepo, new PdoSettingQueryRepository($this->pdo), $provider);

        $service->updateValue(new UpdateSettingValueCommand('custom_setting', 'ok:v2'));
        self::assertSame('ok:v2', $this->storedValue('custom_setting'));

        try {
            $service->updateValue(new UpdateSettingValueCommand('custom_setting', 'bad'));
            self::fail('Expected SettingsInvalidArgumentException.');
        } catch (SettingsInvalidArgumentException) {
            self::assertSame('ok:v2', $this->storedValue('custom_setting'));
        }
    }

    public function testGuardedNoOpInsideRepeatableReadOuterTransactionWithOlderSnapshotSucceeds(): void
    {
        $this->seed('rr_anchor_key', 'anchor', 'string', true);
        $this->seed('rr_noop_key', '0', 'bool', true);

        $sessionA = IntegrationDatabase::connect([
            IntegrationDatabase::mysqlAttr('ATTR_FOUND_ROWS') => false,
        ]);
        $sessionB = IntegrationDatabase::connect();
        $observer = IntegrationDatabase::connect();

        // Ensure Session A runs under classic InnoDB REPEATABLE READ (disabling MariaDB 11.6+
        // innodb_snapshot_isolation so FOR UPDATE reads the latest committed row while plain SELECT
        // reads the older transaction snapshot, matching standard MySQL/InnoDB RR behavior).
        $isolationStmt = $sessionA->query('SELECT @@SESSION.tx_isolation');
        self::assertNotFalse($isolationStmt);
        self::assertSame('REPEATABLE-READ', $isolationStmt->fetchColumn());
        $isolationStmt->closeCursor();
        $sessionA->exec('SET SESSION innodb_snapshot_isolation = OFF');

        // Session A begins an outer caller-owned transaction and establishes an older RR snapshot
        // before Session B commits its update to 'rr_noop_key'.
        $commandRepo = null;
        $writeInvoked = false;
        $firstFailure = null;

        $sessionA->beginTransaction();
        try {
            $snapshotStmt = $sessionA->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
            $snapshotStmt->execute(['key' => 'rr_anchor_key']);
            self::assertSame('anchor', $snapshotStmt->fetchColumn());
            $snapshotStmt->closeCursor();

            // Session B updates 'rr_noop_key' to '1' with a pinned updated_at and commits.
            $sessionB->exec(
                "UPDATE `maa_settings_settings` SET `setting_value` = '1', `updated_at` = '2000-01-01 00:00:00'"
                . " WHERE `setting_key` = 'rr_noop_key'",
            );

            // Confirm Session A's non-locking MVCC snapshot still sees the older value '0'.
            $staleReadStmt = $sessionA->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
            $staleReadStmt->execute(['key' => 'rr_noop_key']);
            self::assertSame('0', $staleReadStmt->fetchColumn());
            $staleReadStmt->closeCursor();

            // Session A now requests a guarded management update to '1' (a no-op against the current locked row,
            // while Session A's non-locking MVCC snapshot still sees '0').
            $commandRepo = new PdoSettingCommandRepository($sessionA);
            $queryRepo = new PdoSettingQueryRepository($sessionA);
            $service = new SettingManagementService($commandRepo, $queryRepo);

            $writeInvoked = true;
            $service->updateValue(new UpdateSettingValueCommand('rr_noop_key', '1'));

            $settlement = $commandRepo->lastSettlement();
            self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
            self::assertSame(TransactionAttemptOwnershipEnum::HostSavepoint, $settlement->ownership);
            self::assertSame(TransactionAttemptOperationOutcomeEnum::PendingHost, $settlement->operationOutcome);
            self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);
            self::assertTrue($sessionA->inTransaction());

            $sessionA->commit();
        } catch (\Throwable $failure) {
            $firstFailure = $failure;

            throw $failure;
        } finally {
            $canRollback = ! $writeInvoked;
            if ($writeInvoked && $commandRepo !== null) {
                $receipt = $commandRepo->lastSettlement();
                $canRollback = $receipt instanceof TransactionAttemptSettlementDTO
                    && $receipt->hostAction !== TransactionAttemptHostActionEnum::StopAndReconcileConnection;
            }

            if ($canRollback) {
                try {
                    if ($sessionA->inTransaction()) {
                        $sessionA->rollBack();
                    }
                } catch (\Throwable $cleanupFailure) {
                    if ($firstFailure === null) {
                        throw $cleanupFailure;
                    }
                }
            }

            // Retire write connection references without SQL before tearDown() runs DROP TABLE.
            unset($service, $commandRepo, $queryRepo, $sessionA);
        }

        // Verify current persisted state from a fresh observer (never from Session A's old snapshot).
        $obsStmt = $observer->prepare('SELECT `setting_value`, `updated_at` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $obsStmt->execute(['key' => 'rr_noop_key']);
        $persisted = $obsStmt->fetch(PDO::FETCH_ASSOC);
        $obsStmt->closeCursor();

        self::assertIsArray($persisted);
        self::assertSame('1', $persisted['setting_value']);
        self::assertSame('2000-01-01 00:00:00', $persisted['updated_at']);
    }

    /** @phpstan-impure */
    private function storedValue(string $key): string
    {
        $stmt = $this->pdo->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        self::assertIsString($value);

        return $value;
    }

    private function storedType(string $key): string
    {
        $stmt = $this->pdo->prepare('SELECT `value_type` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        self::assertIsString($value);

        return $value;
    }

    private function storedEditable(string $key): int
    {
        $stmt = $this->pdo->prepare('SELECT `is_admin_editable` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}

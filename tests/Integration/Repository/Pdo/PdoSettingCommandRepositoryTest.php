<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration\Repository\Pdo;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsStorageErrorCodeEnum;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use Maatify\Settings\Tests\Integration\Support\IntegrationDatabase;
use Maatify\Settings\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PDOException;

final class PdoSettingCommandRepositoryTest extends MariaDbTestCase
{
    private PdoSettingCommandRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed('maintenance', '0', 'bool', true);

        $this->repository = new PdoSettingCommandRepository($this->pdo);
    }

    public function testUpdateValueSuccessAndPublishesMatchedMutationSettlement(): void
    {
        $command = new UpdateSettingValueCommand('maintenance', '1');

        $result = $this->repository->updateValue($command);

        self::assertTrue($result);
        self::assertSame('1', $this->storedValue('maintenance'));

        $settlement = $this->repository->lastSettlement();
        self::assertInstanceOf(MatchedMutationSettlementDTO::class, $settlement);
        self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $settlement->disposition);
    }

    public function testUpdateValueNotFoundReturnsFalseAndPublishesNoMatchSettlement(): void
    {
        $command = new UpdateSettingValueCommand('unknown_key', 'new_value');

        $result = $this->repository->updateValue($command);

        self::assertFalse($result);
        $settlement = $this->repository->lastSettlement();
        self::assertInstanceOf(MatchedMutationSettlementDTO::class, $settlement);
        self::assertSame(MatchedMutationOperationOutcomeEnum::NoMatch, $settlement->operationOutcome);
        self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $settlement->disposition);
    }

    public function testUpdateValueWithLongStringEmptyStringAndSpecialCharacters(): void
    {
        $longValue = str_repeat('x', 255);
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', $longValue)));
        self::assertSame($longValue, $this->storedValue('maintenance'));

        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', '')));
        self::assertSame('', $this->storedValue('maintenance'));

        $special = "special'chars\"quotes\\backslash";
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', $special)));
        self::assertSame($special, $this->storedValue('maintenance'));
    }

    public function testUpdateValueWithMultibyteValueRoundTripsThroughUtf8mb4(): void
    {
        $value = 'مرحبا 🌍';
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', $value)));

        self::assertSame($value, $this->storedValue('maintenance'));
    }

    public function testUpdateValueWithCollationAndNumericLookingTextKeys(): void
    {
        $this->seed('00123', 'first', 'string', true);
        $this->seed('123', 'second', 'string', true);

        // Case-insensitive collation match on text key
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('MAINTENANCE', '1')));
        self::assertSame('1', $this->storedValue('maintenance'));

        // Numeric-looking text keys are not cast or collapsed to integers
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('00123', 'updated_leading_zeros')));
        self::assertSame('updated_leading_zeros', $this->storedValue('00123'));
        self::assertSame('second', $this->storedValue('123'));
    }

    public function testUpdateValueSameValuePreservesUpdatedAtWhileChangedValueRefreshesIt(): void
    {
        $this->pdo->exec("UPDATE `maa_settings_settings` SET `updated_at` = '2000-01-01 00:00:00' WHERE `setting_key` = 'maintenance'");

        // No-op: identical value returns true and leaves updated_at untouched
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', '0')));
        self::assertSame('2000-01-01 00:00:00', $this->storedUpdatedAt('maintenance'));

        // Changed value returns true and refreshes updated_at
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', '1')));
        self::assertGreaterThan('2000-01-01 00:00:00', $this->storedUpdatedAt('maintenance'));
    }

    public function testUpdateValueWithFoundRowsTrueAndFalseForChangedIdenticalAndMissing(): void
    {
        foreach ([false, true] as $foundRows) {
            $pdo = IntegrationDatabase::connect([IntegrationDatabase::mysqlAttr('ATTR_FOUND_ROWS') => $foundRows]);
            $repo = new PdoSettingCommandRepository($pdo);

            $pdo->exec("UPDATE `maa_settings_settings` SET `setting_value` = '0', `updated_at` = '2000-01-01 00:00:00' WHERE `setting_key` = 'maintenance'");

            // Identical value (no-op)
            self::assertTrue($repo->updateValue(new UpdateSettingValueCommand('maintenance', '0')));
            self::assertSame('2000-01-01 00:00:00', $this->storedUpdatedAt('maintenance'));

            // Changed value
            self::assertTrue($repo->updateValue(new UpdateSettingValueCommand('maintenance', '1')));
            self::assertSame('1', $this->storedValue('maintenance'));
            self::assertGreaterThan('2000-01-01 00:00:00', $this->storedUpdatedAt('maintenance'));

            // Missing key
            self::assertFalse($repo->updateValue(new UpdateSettingValueCommand('missing_key', '1')));
        }
    }

    public function testUpdateValueRejectsOverlengthValueWithoutMutation(): void
    {
        try {
            $this->repository->updateValue(new UpdateSettingValueCommand('maintenance', str_repeat('x', 256)));
            self::fail('Expected PDOException.');
        } catch (PDOException) {
            self::assertSame('0', $this->storedValue('maintenance'));
            $settlement = $this->repository->lastSettlement();
            self::assertInstanceOf(MatchedMutationSettlementDTO::class, $settlement);
            self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $settlement->disposition);
        }
    }

    public function testExplicitTrustedSchemaConstructorWorksForDirectAndGuardedWrites(): void
    {
        $repo = new PdoSettingCommandRepository($this->pdo, 'settings_integration');

        self::assertTrue($repo->updateValue(new UpdateSettingValueCommand('maintenance', '1')));
        self::assertSame('1', $this->storedValue('maintenance'));

        self::assertTrue($repo->updateValueGuarded(
            new UpdateSettingValueCommand('maintenance', '0'),
            static function (SettingDTO $dto): void {
                self::assertSame('1', $dto->settingValue);
            },
        ));
        self::assertSame('0', $this->storedValue('maintenance'));
    }

    public function testNonStrictSqlModeIsRefusedWithoutMutationOrSessionChange(): void
    {
        $pdo = IntegrationDatabase::connect();
        $pdo->exec("SET SESSION sql_mode = ''");
        $repo = new PdoSettingCommandRepository($pdo);

        // Direct updateValue refused by shared matched mutation admission
        try {
            $repo->updateValue(new UpdateSettingValueCommand('maintenance', str_repeat('a', 260)));
            self::fail('Expected InvalidTransactionConfigurationException.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame('0', $this->storedValue('maintenance'));
            $settlement = $repo->lastSettlement();
            self::assertInstanceOf(MatchedMutationSettlementDTO::class, $settlement);
            self::assertSame(MatchedMutationDispositionEnum::NoAccess, $settlement->disposition);
            self::assertSame('', $this->sessionSqlMode($pdo));
        }

        // Guarded updateValueGuarded refused by settings strict SQL mode gate (existing & missing keys)
        foreach (['maintenance', 'non_existent'] as $key) {
            try {
                $repo->updateValueGuarded(
                    new UpdateSettingValueCommand($key, str_repeat('a', 260)),
                    static function (): void {
                        self::fail('Validation must not run on a non-strict session.');
                    },
                );
                self::fail('Expected SettingsStorageException.');
            } catch (SettingsStorageException $exception) {
                self::assertSame(SettingsStorageErrorCodeEnum::STRICT_SQL_MODE_REQUIRED, $exception->getErrorCode());
                self::assertSame('0', $this->storedValue('maintenance'));
                self::assertSame('', $this->sessionSqlMode($pdo));
                $settlement = $repo->lastSettlement();
                self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
                self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);
            }
        }
    }

    public function testSilentErrorModeIsRefusedWithoutMutatingPdoAttributes(): void
    {
        $pdo = IntegrationDatabase::connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $repo = new PdoSettingCommandRepository($pdo);

        try {
            $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $exception) {
            self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $exception->getErrorCode());
            self::assertSame(PDO::ERRMODE_SILENT, $pdo->getAttribute(PDO::ATTR_ERRMODE));
            self::assertSame('0', $this->storedValue('maintenance'));
            self::assertNull($repo->lastSettlement());
        }

        try {
            $repo->updateValueGuarded(new UpdateSettingValueCommand('maintenance', '1'), static function (): void {});
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $exception) {
            self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $exception->getErrorCode());
            self::assertSame(PDO::ERRMODE_SILENT, $pdo->getAttribute(PDO::ATTR_ERRMODE));
            self::assertNull($repo->lastSettlement());
        }
    }

    public function testGuardedUpdatePreservesUpdatedAtOnNoOpAndRefreshesOnChangeWithFoundRowsBothModes(): void
    {
        foreach ([false, true] as $foundRows) {
            $pdo = IntegrationDatabase::connect([IntegrationDatabase::mysqlAttr('ATTR_FOUND_ROWS') => $foundRows]);
            $repo = new PdoSettingCommandRepository($pdo);

            $pdo->exec("UPDATE `maa_settings_settings` SET `setting_value` = '0', `updated_at` = '2000-01-01 00:00:00' WHERE `setting_key` = 'maintenance'");

            // No-op
            self::assertTrue($repo->updateValueGuarded(
                new UpdateSettingValueCommand('maintenance', '0'),
                static function (SettingDTO $dto): void {
                    self::assertSame('0', $dto->settingValue);
                },
            ));
            self::assertSame('2000-01-01 00:00:00', $this->storedUpdatedAt('maintenance'));

            // Changed
            self::assertTrue($repo->updateValueGuarded(
                new UpdateSettingValueCommand('maintenance', '1'),
                static function (SettingDTO $dto): void {
                    self::assertSame('0', $dto->settingValue);
                },
            ));
            self::assertSame('1', $this->storedValue('maintenance'));
            self::assertGreaterThan('2000-01-01 00:00:00', $this->storedUpdatedAt('maintenance'));

            $settlement = $repo->lastSettlement();
            self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
            self::assertSame(TransactionAttemptOwnershipEnum::Owned, $settlement->ownership);
            self::assertSame(TransactionAttemptOperationOutcomeEnum::Committed, $settlement->operationOutcome);
            self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);
        }
    }

    public function testGuardedUpdateRejectsReentrantCallWithoutClobberingOuterSettlement(): void
    {
        try {
            $this->repository->updateValueGuarded(
                new UpdateSettingValueCommand('maintenance', '1'),
                function (): void {
                    $this->repository->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
                },
            );
            self::fail('Expected SettingsStorageException on reentry.');
        } catch (SettingsStorageException $exception) {
            self::assertSame(SettingsStorageErrorCodeEnum::REENTRANT_WRITE_REJECTED, $exception->getErrorCode());
            self::assertSame('0', $this->storedValue('maintenance'));

            $settlement = $this->repository->lastSettlement();
            self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
            self::assertSame(TransactionAttemptOperationOutcomeEnum::RolledBack, $settlement->operationOutcome);
            self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);
        }
    }

    public function testOuterCallerOwnedTransactionPendingVisibilityCommitRollbackAndLocalUndo(): void
    {
        $observer = IntegrationDatabase::connect();
        $this->seed('other_key', 'before', 'string', true);

        // 1. Direct updateValue inside outer transaction: pending until commit, rolled back on outer rollback
        $this->pdo->beginTransaction();
        self::assertTrue($this->repository->updateValue(new UpdateSettingValueCommand('maintenance', '1')));
        $directSettlement = $this->repository->lastSettlement();
        self::assertInstanceOf(MatchedMutationSettlementDTO::class, $directSettlement);
        self::assertSame(MatchedMutationDispositionEnum::HostActiveConfirmed, $directSettlement->disposition);
        self::assertSame('0', $this->storedValueOn($observer, 'maintenance')); // pending, not durable
        $this->pdo->rollBack();
        self::assertSame('0', $this->storedValueOn($observer, 'maintenance'));

        // 2. Guarded updateValueGuarded inside outer transaction: local failure undoes only local savepoint, preserving prior outer work
        $this->pdo->beginTransaction();
        $this->pdo->exec("UPDATE `maa_settings_settings` SET `setting_value` = 'prior_outer_work' WHERE `setting_key` = 'other_key'");

        self::assertTrue($this->repository->updateValueGuarded(
            new UpdateSettingValueCommand('maintenance', '1'),
            static function (): void {},
        ));
        $guardedSettlement = $this->repository->lastSettlement();
        self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $guardedSettlement);
        self::assertSame(TransactionAttemptOwnershipEnum::HostSavepoint, $guardedSettlement->ownership);
        self::assertSame(TransactionAttemptOperationOutcomeEnum::PendingHost, $guardedSettlement->operationOutcome);
        self::assertSame('0', $this->storedValueOn($observer, 'maintenance'));

        // Validation failure inside outer transaction must undo only the failed operation, keeping prior outer work intact
        try {
            $this->repository->updateValueGuarded(
                new UpdateSettingValueCommand('maintenance', 'bad'),
                static function (): void {
                    throw SettingsInvalidArgumentException::invalidValueForType('bad', 'Boolean');
                },
            );
            self::fail('Expected SettingsInvalidArgumentException.');
        } catch (SettingsInvalidArgumentException) {
            $failSettlement = $this->repository->lastSettlement();
            self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $failSettlement);
            self::assertSame(TransactionAttemptOwnershipEnum::HostSavepoint, $failSettlement->ownership);
            self::assertSame(TransactionAttemptOperationOutcomeEnum::LocalUndone, $failSettlement->operationOutcome);
            self::assertSame(TransactionAttemptHostActionEnum::None, $failSettlement->hostAction);
        }

        // Missing key inside outer transaction discards savepoint without affecting outer transaction
        self::assertFalse($this->repository->updateValueGuarded(
            new UpdateSettingValueCommand('does_not_exist', '1'),
            static function (): void {
                self::fail('Validation must not run for missing key.');
            },
        ));

        self::assertTrue($this->pdo->inTransaction());
        $this->pdo->commit();

        self::assertSame('prior_outer_work', $this->storedValueOn($observer, 'other_key'));
        self::assertSame('1', $this->storedValueOn($observer, 'maintenance'));
    }

    public function testGuardedUpdateRejectsOverlengthValueWithOriginalPdoExceptionAndConfirmedSettlement(): void
    {
        try {
            $this->repository->updateValueGuarded(
                new UpdateSettingValueCommand('maintenance', str_repeat('x', 256)),
                static function (): void {},
            );
            self::fail('Expected PDOException.');
        } catch (PDOException) {
            // Inspect settlement BEFORE issuing any subsequent SQL on $this->pdo.
            $settlement = $this->repository->lastSettlement();
            self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
            self::assertSame(TransactionAttemptOwnershipEnum::Owned, $settlement->ownership);
            self::assertSame(TransactionAttemptOperationOutcomeEnum::RolledBack, $settlement->operationOutcome);
            self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);

            self::assertSame('0', $this->storedValue('maintenance'));
        }
    }

    public function testMissingTablePropagatesOriginalPdoExceptionNeverNotFoundOnDirectAndGuardedWrites(): void
    {
        $this->pdo->exec('DROP TABLE `maa_settings_settings`');

        try {
            $this->repository->updateValueGuarded(
                new UpdateSettingValueCommand('maintenance', '1'),
                static function (): void {
                    self::fail('Validation must not run when locking read fails.');
                },
            );
            self::fail('Expected PDOException.');
        } catch (PDOException) {
            $settlement = $this->repository->lastSettlement();
            self::assertInstanceOf(TransactionAttemptSettlementDTO::class, $settlement);
            self::assertSame(TransactionAttemptOperationOutcomeEnum::RolledBack, $settlement->operationOutcome);
            self::assertSame(TransactionAttemptHostActionEnum::None, $settlement->hostAction);
        }

        try {
            $this->repository->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
            self::fail('Expected PDOException.');
        } catch (PDOException) {
            $settlement = $this->repository->lastSettlement();
            self::assertInstanceOf(MatchedMutationSettlementDTO::class, $settlement);
            self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $settlement->disposition);
        }
    }

    private function storedValue(string $key): string
    {
        return $this->storedValueOn($this->pdo, $key);
    }

    /** @phpstan-impure */
    private function storedValueOn(PDO $pdo, string $key): string
    {
        $stmt = $pdo->prepare('SELECT `setting_value` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        self::assertIsString($value);

        return $value;
    }

    private function storedUpdatedAt(string $key): string
    {
        $stmt = $this->pdo->prepare('SELECT `updated_at` FROM `maa_settings_settings` WHERE `setting_key` = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        self::assertIsString($value);

        return $value;
    }

    private function sessionSqlMode(PDO $pdo): string
    {
        $stmt = $pdo->query('SELECT @@SESSION.sql_mode');
        self::assertNotFalse($stmt);
        $value = $stmt->fetchColumn();
        self::assertIsString($value);

        return $value;
    }
}

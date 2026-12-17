<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository\Pdo;

use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\GuardedSettingCommandRepositoryInterface;
use PDO;
use PDOStatement;
use Throwable;

/**
 * MySQL/MariaDB implementation of {@see GuardedSettingCommandRepositoryInterface} over a
 * caller-supplied PDO connection and the `maa_settings_settings` table of `schema/settings.sql`.
 *
 * Prerequisites owned by the calling application:
 * - An eligible native `PDO` or `Pdo\Mysql` connection using the `mysql` driver,
 *   `PDO::ERRMODE_EXCEPTION`, the default statement class, non-persistent pooling, and
 *   multi-statements disabled at construction (`Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`).
 * - A strict SQL session (`STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`), normal `InnoDB`
 *   transaction semantics (`READ COMMITTED` or `REPEATABLE READ`, read-write, `foreign_key_checks=1`,
 *   `unique_checks=1`), and serialized use of the connection with no switching of schema/session
 *   state during an operation. The repository never mutates PDO attributes or session variables.
 *
 * Ownership and settlement:
 * - On an eligible idle connection with server autocommit enabled, each write owns one bounded
 *   transaction (committed or rolled back explicitly without chain or release).
 * - Inside an active caller-owned transaction, each write joins via an operation savepoint and
 *   never ends the outer transaction; a successful result remains pending until the caller commits.
 * - Inspect {@see self::lastSettlement()} after every return or throw before issuing any further
 *   SQL on the connection, and follow the shared `disposition` / `hostAction` contract.
 */
final class PdoSettingCommandRepository implements GuardedSettingCommandRepositoryInterface
{
    private const TABLE_NAME = 'maa_settings_settings';
    private const IDENTIFIER_PATTERN = '/\A[A-Za-z_][A-Za-z_0-9]{0,63}\z/';

    private readonly PdoSettingRowHydrator $hydrator;
    private readonly ?SafeMatchedIdentityMutationPlan $staticPlan;
    private bool $inFlight = false;
    private MatchedMutationSettlementDTO|TransactionAttemptSettlementDTO|null $lastSettlement = null;

    /**
     * @param PDO         $pdo    connection to the database that holds the settings table
     * @param string|null $schema optional trusted schema name; when omitted, `updateValue()` resolves
     *                            the active schema via `SELECT DATABASE()` per call and
     *                            `updateValueGuarded()` targets the unqualified `maa_settings_settings` table
     *
     * @throws InvalidTransactionConfigurationException when a supplied `$schema` is not a valid SQL identifier
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $schema = null,
    ) {
        $this->hydrator = new PdoSettingRowHydrator();
        $this->staticPlan = $schema !== null ? $this->buildPlan($schema) : null;
    }

    /**
     * Updates the stored value of the setting with the command's key through
     * {@see PdoSafeMatchedMutationAttempt::runByIdentity()}.
     *
     * This is the low-level direct write surface: it does not enforce editability or value-type
     * rules (those belong to {@see \Maatify\Settings\Management\Service\SettingManagementService}).
     * The key is matched through the column's collation without casting or case-folding.
     * `updated_at` is refreshed by the database only when the stored value actually changes.
     *
     * @return bool true when the setting existed and the matched mutation settled (including an
     *              identical-value no-op); false only for a confirmed missing key
     *
     * @throws SettingsStorageException                 when `PDO::ERRMODE_EXCEPTION` is not active, a reentrant write is attempted, or the active schema cannot be resolved
     * @throws InvalidTransactionConfigurationException when connection settings or transaction state are ineligible for matched mutation
     * @throws MatchedMutationExecutionException        when the shared matched mutation cannot confirm execution or settlement
     * @throws \PDOException                            when the database driver throws (for example a value longer than 255 characters in strict SQL mode)
     */
    public function updateValue(UpdateSettingValueCommand $command): bool
    {
        if ($this->inFlight) {
            throw SettingsStorageException::reentrantWrite('updateValue');
        }

        $this->inFlight = true;
        $this->lastSettlement = null;
        $attempt = null;

        try {
            $this->assertExceptionErrorMode();
            $plan = $this->staticPlan ?? $this->buildPlan($this->resolveCurrentSchema());
            $attempt = new PdoSafeMatchedMutationAttempt();

            return $attempt->runByIdentity(
                $this->pdo,
                $plan,
                $command->settingKey,
                ['setting_value' => $command->settingValue],
            );
        } finally {
            if ($attempt !== null) {
                $this->lastSettlement = $attempt->settlement();
            }
            $this->inFlight = false;
        }
    }

    /**
     * Atomically locks the target setting row, runs `$validate` against the locked
     * {@see SettingDTO}, and updates only `setting_value` within one
     * {@see PdoTransactionAttempt::runWithDecision()} scope.
     *
     * @param callable(SettingDTO): void $validate pure validation callback (no SQL/I/O, no reentry, no transaction control)
     *
     * @return bool true when the setting existed, passed validation, and the update settled
     *              (including an identical-value no-op); false only for a confirmed missing key
     *
     * @throws SettingsStorageException                 when `PDO::ERRMODE_EXCEPTION` is not active, strict SQL mode is absent, a reentrant write is attempted, a statement/cursor check fails, the row is malformed, or the guarded UPDATE observes a contradiction
     * @throws InvalidTransactionConfigurationException when the connection or transaction state is ineligible for a transaction attempt
     * @throws TransactionExecutionException            when the shared transaction attempt cannot confirm session, savepoint, or transaction settlement
     * @throws \PDOException                            when the database driver throws
     * @throws Throwable                                any throwable raised by `$validate` propagates unchanged after local rollback/undo
     */
    public function updateValueGuarded(UpdateSettingValueCommand $command, callable $validate): bool
    {
        if ($this->inFlight) {
            throw SettingsStorageException::reentrantWrite('updateValueGuarded');
        }

        $this->inFlight = true;
        $this->lastSettlement = null;
        $attempt = null;

        try {
            $this->assertExceptionErrorMode();
            $attempt = new PdoTransactionAttempt();

            /** @var bool $updated */
            $updated = $attempt->runWithDecision(
                $this->pdo,
                function () use ($command, $validate): TransactionDecisionCommand {
                    $this->assertStrictSqlMode('updateValueGuarded');

                    $setting = $this->lockSettingByKey($command->settingKey);
                    if ($setting === null) {
                        return TransactionDecisionCommand::discard(false);
                    }

                    $validate($setting);

                    $this->executeGuardedUpdate($setting, $command->settingValue);

                    return TransactionDecisionCommand::apply(true);
                },
            );

            return $updated;
        } finally {
            if ($attempt !== null) {
                $this->lastSettlement = $attempt->settlement();
            }
            $this->inFlight = false;
        }
    }

    /**
     * Returns the immutable shared settlement receipt published by the most recent completed write
     * invocation on this repository instance, without performing I/O.
     *
     * Returns `null` before any write has settled, while a write is in progress, or when the most
     * recent write failed before the shared persistence attempt ran (for example on an error-mode
     * or schema-resolution failure). `null` is never clearance to assume connection health.
     */
    public function lastSettlement(): MatchedMutationSettlementDTO|TransactionAttemptSettlementDTO|null
    {
        return $this->lastSettlement;
    }

    private function buildPlan(string $schema): SafeMatchedIdentityMutationPlan
    {
        return new SafeMatchedIdentityMutationPlan(
            schema: $schema,
            table: self::TABLE_NAME,
            keyColumns: ['setting_key' => MatchedMutationIdentityDomain::text()],
            writableColumns: ['setting_value'],
        );
    }

    private function tableReference(): string
    {
        if ($this->schema !== null) {
            return '`' . $this->schema . '`.`' . self::TABLE_NAME . '`';
        }

        return '`' . self::TABLE_NAME . '`';
    }

    private function assertExceptionErrorMode(): void
    {
        $mode = $this->pdo->getAttribute(PDO::ATTR_ERRMODE);

        if ($mode !== PDO::ERRMODE_EXCEPTION) {
            $reason = is_int($mode)
                ? 'got mode ' . $mode
                : 'error mode could not be verified';

            throw SettingsStorageException::unsupportedPdoErrorMode($reason);
        }
    }

    private function resolveCurrentSchema(): string
    {
        $stmt = $this->pdo->query('SELECT DATABASE()');
        if ($stmt === false) {
            throw SettingsStorageException::writeStatementFailed('updateValue', 'resolveSchema:query');
        }

        $schema = $this->withinCursor(
            $stmt,
            'updateValue',
            'resolveSchema:closeCursor',
            function () use ($stmt): mixed {
                /** @var mixed $row */
                $row = $stmt->fetch(PDO::FETCH_NUM);
                $this->assertWriteStatementSucceeded($stmt, 'updateValue', 'resolveSchema:fetch');

                if ($row === false || ! is_array($row) || count($row) !== 1) {
                    throw SettingsStorageException::schemaResolutionFailed('SELECT DATABASE() returned no schema row');
                }

                /** @var mixed $extra */
                $extra = $stmt->fetch(PDO::FETCH_NUM);
                $this->assertWriteStatementSucceeded($stmt, 'updateValue', 'resolveSchema:eof');

                if ($extra !== false) {
                    throw SettingsStorageException::schemaResolutionFailed('SELECT DATABASE() returned more than one row');
                }

                return $row[0];
            },
        );

        if (! is_string($schema) || $schema === '') {
            throw SettingsStorageException::schemaResolutionFailed('no active database selected');
        }

        if (preg_match(self::IDENTIFIER_PATTERN, $schema) !== 1) {
            throw SettingsStorageException::schemaResolutionFailed('active database name is not a supported SQL identifier');
        }

        return $schema;
    }

    private function assertStrictSqlMode(string $operation): void
    {
        $stmt = $this->pdo->query('SELECT @@SESSION.sql_mode');
        if ($stmt === false) {
            throw SettingsStorageException::writeStatementFailed($operation, 'strictSqlMode:query');
        }

        $sqlMode = $this->withinCursor(
            $stmt,
            $operation,
            'strictSqlMode:closeCursor',
            function () use ($stmt, $operation): mixed {
                /** @var mixed $row */
                $row = $stmt->fetch(PDO::FETCH_NUM);
                $this->assertWriteStatementSucceeded($stmt, $operation, 'strictSqlMode:fetch');

                if ($row === false || ! is_array($row) || count($row) !== 1) {
                    throw SettingsStorageException::strictSqlModeRequired('session sql_mode could not be read');
                }

                /** @var mixed $extra */
                $extra = $stmt->fetch(PDO::FETCH_NUM);
                $this->assertWriteStatementSucceeded($stmt, $operation, 'strictSqlMode:eof');

                if ($extra !== false) {
                    throw SettingsStorageException::strictSqlModeRequired('session sql_mode probe returned more than one row');
                }

                return $row[0];
            },
        );

        if (! is_string($sqlMode)) {
            throw SettingsStorageException::strictSqlModeRequired('session sql_mode is not a string');
        }

        $modes = explode(',', $sqlMode);
        $isStrict = in_array('STRICT_TRANS_TABLES', $modes, true)
            || in_array('STRICT_ALL_TABLES', $modes, true);

        if (! $isStrict) {
            throw SettingsStorageException::strictSqlModeRequired('session is not in strict SQL mode');
        }
    }

    private function lockSettingByKey(string $settingKey): ?SettingDTO
    {
        $sql = sprintf(
            'SELECT `id`, `setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`, `created_at`, `updated_at`'
            . ' FROM %s WHERE `setting_key` = :setting_key FOR UPDATE',
            $this->tableReference(),
        );

        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false) {
            throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'lockRead:prepare');
        }

        return $this->withinCursor(
            $stmt,
            'updateValueGuarded',
            'lockRead:closeCursor',
            function () use ($stmt, $settingKey): ?SettingDTO {
                if (! $stmt->execute(['setting_key' => $settingKey])) {
                    throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'lockRead:execute');
                }

                /** @var mixed $row */
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $this->assertWriteStatementSucceeded($stmt, 'updateValueGuarded', 'lockRead:fetch');

                if ($row === false) {
                    return null;
                }

                if (! is_array($row)) {
                    throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'lockRead:fetch');
                }

                /** @var mixed $extra */
                $extra = $stmt->fetch(PDO::FETCH_ASSOC);
                $this->assertWriteStatementSucceeded($stmt, 'updateValueGuarded', 'lockRead:eof');

                if ($extra !== false) {
                    throw SettingsStorageException::writeGuardContradiction(
                        'updateValueGuarded',
                        'locking read returned more than one row for unique setting_key',
                    );
                }

                /** @var array<int|string, mixed> $row */
                return $this->hydrator->hydrateDetail($row);
            },
        );
    }

    private function executeGuardedUpdate(SettingDTO $locked, string $newValue): void
    {
        $sql = sprintf(
            'UPDATE %s SET `setting_value` = :setting_value'
            . ' WHERE `id` = :id'
            . ' AND `setting_key` = :setting_key'
            . ' AND `is_admin_editable` = :is_admin_editable'
            . ' AND CAST(`value_type` AS BINARY) = CAST(:value_type AS BINARY)',
            $this->tableReference(),
        );

        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false) {
            throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'update:prepare');
        }

        $affected = $this->withinCursor(
            $stmt,
            'updateValueGuarded',
            'update:closeCursor',
            function () use ($stmt, $locked, $newValue): int {
                $bound = $stmt->bindValue(':setting_value', $newValue, PDO::PARAM_STR)
                    && $stmt->bindValue(':id', $locked->id, PDO::PARAM_INT)
                    && $stmt->bindValue(':setting_key', $locked->settingKey, PDO::PARAM_STR)
                    && $stmt->bindValue(':is_admin_editable', $locked->isAdminEditable ? 1 : 0, PDO::PARAM_INT)
                    && $stmt->bindValue(':value_type', $locked->valueType, PDO::PARAM_STR);

                if (! $bound) {
                    throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'update:bind');
                }

                if (! $stmt->execute()) {
                    throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'update:execute');
                }

                $this->assertWriteStatementSucceeded($stmt, 'updateValueGuarded', 'update:execute');

                return $stmt->rowCount();
            },
        );

        if ($affected === 1) {
            return;
        }

        if ($affected === 0) {
            $this->verifyNoOpReadback($locked, $newValue);

            return;
        }

        throw SettingsStorageException::writeGuardContradiction(
            'updateValueGuarded',
            'guarded UPDATE returned an unexpected row count (' . $affected . ')',
        );
    }

    private function verifyNoOpReadback(SettingDTO $locked, string $expectedValue): void
    {
        $sql = sprintf(
            'SELECT `id`, `setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`, `created_at`, `updated_at`'
            . ' FROM %s WHERE `id` = :id',
            $this->tableReference(),
        );

        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false) {
            throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'readback:prepare');
        }

        $current = $this->withinCursor(
            $stmt,
            'updateValueGuarded',
            'readback:closeCursor',
            function () use ($stmt, $locked): SettingDTO {
                if (! $stmt->bindValue(':id', $locked->id, PDO::PARAM_INT)) {
                    throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'readback:bind');
                }

                if (! $stmt->execute()) {
                    throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'readback:execute');
                }

                /** @var mixed $row */
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $this->assertWriteStatementSucceeded($stmt, 'updateValueGuarded', 'readback:fetch');

                if ($row === false) {
                    throw SettingsStorageException::writeGuardContradiction(
                        'updateValueGuarded',
                        'locked row disappeared before guarded UPDATE could settle',
                    );
                }

                if (! is_array($row)) {
                    throw SettingsStorageException::writeStatementFailed('updateValueGuarded', 'readback:fetch');
                }

                /** @var mixed $extra */
                $extra = $stmt->fetch(PDO::FETCH_ASSOC);
                $this->assertWriteStatementSucceeded($stmt, 'updateValueGuarded', 'readback:eof');

                if ($extra !== false) {
                    throw SettingsStorageException::writeGuardContradiction(
                        'updateValueGuarded',
                        'no-op readback returned more than one row for primary key',
                    );
                }

                /** @var array<int|string, mixed> $row */
                return $this->hydrator->hydrateDetail($row);
            },
        );

        if (
            $current->id !== $locked->id
            || $current->settingKey !== $locked->settingKey
            || $current->isAdminEditable !== $locked->isAdminEditable
            || $current->valueType !== $locked->valueType
            || $current->settingValue !== $expectedValue
        ) {
            throw SettingsStorageException::writeGuardContradiction(
                'updateValueGuarded',
                'zero-row UPDATE did not match the locked setting state or requested value',
            );
        }
    }

    private function assertWriteStatementSucceeded(PDOStatement $stmt, string $operation, string $stage): void
    {
        if ($stmt->errorCode() !== '00000') {
            throw SettingsStorageException::writeStatementFailed($operation, $stage);
        }
    }

    /**
     * Runs `$callback` and guarantees cursor release without masking an earlier throwable.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withinCursor(PDOStatement $stmt, string $operation, string $closeStage, callable $callback): mixed
    {
        $first = null;

        try {
            return $callback();
        } catch (Throwable $failure) {
            $first = $failure;

            throw $failure;
        } finally {
            try {
                $closed = $stmt->closeCursor();
                if ($first === null && ! $closed) {
                    throw SettingsStorageException::writeStatementFailed($operation, $closeStage);
                }
            } catch (Throwable $closeFailure) {
                if ($first === null) {
                    throw $closeFailure;
                }
            }
        }
    }
}

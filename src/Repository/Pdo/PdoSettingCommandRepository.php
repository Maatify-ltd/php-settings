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
 *   `PDO::ERRMODE_EXCEPTION`, the default statement class, a non-persistent connection, and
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
 *   SQL on the connection, and follow the shared `disposition` / `hostAction` contract. Because the
 *   original throwable is preserved even when cleanup cannot be confirmed, catching an exception
 *   alone is never clearance to continue using the connection.
 */
final class PdoSettingCommandRepository implements GuardedSettingCommandRepositoryInterface
{
    private const TABLE_NAME = 'maa_settings_settings';
    private const IDENTIFIER_PATTERN = '/\A[A-Za-z_][A-Za-z_0-9]{0,63}\z/';

    private readonly PdoGuardedWriteExecutor $guardedExecutor;
    private readonly ?SafeMatchedIdentityMutationPlan $staticPlan;
    /** Guards against reentrant writes on the same repository instance before resetting {@see self::$lastSettlement}. */
    private bool $inFlight = false;
    /** Immutable settlement receipt of the most recent completed write, or `null` before any write, while in-flight, or on a pre-attempt failure. */
    private MatchedMutationSettlementDTO|TransactionAttemptSettlementDTO|null $lastSettlement = null;

    /**
     * @param PDO         $pdo    connection to the database that holds the settings table
     * @param string|null $schema optional trusted schema name; when supplied, it is validated at
     *                            construction and used by both `updateValue()` and
     *                            `updateValueGuarded()`. When omitted (`null`), `updateValue()`
     *                            resolves the active schema via `SELECT DATABASE()` per call
     *                            (never cached) and `updateValueGuarded()` targets the active
     *                            connection's unqualified `maa_settings_settings` table.
     *
     * @throws InvalidTransactionConfigurationException at construction (producing no write receipt) when a supplied `$schema` is not a valid SQL identifier
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $schema = null,
    ) {
        $this->guardedExecutor = new PdoGuardedWriteExecutor();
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
     *              identical-value no-op; pending when inside a caller-owned transaction); false
     *              only for a confirmed missing key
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
     * When `$validate` or SQL throws, local rollback or savepoint undo is attempted by the shared
     * transaction attempt while preserving the original throwable unchanged even if cleanup fails;
     * inspect {@see self::lastSettlement()} before any further SQL to see what was confirmed.
     *
     * @param callable(SettingDTO): void $validate pure validation callback (no SQL/I/O, no reentry, no transaction control)
     *
     * @return bool true when the setting existed, passed validation, and the update settled
     *              (including an identical-value no-op; pending when inside a caller-owned
     *              transaction); false only for a confirmed missing key
     *
     * @throws SettingsStorageException                 when `PDO::ERRMODE_EXCEPTION` is not active, strict SQL mode is absent, a reentrant write is attempted, a statement/cursor check fails, the row is malformed, or the guarded UPDATE observes a contradiction
     * @throws InvalidTransactionConfigurationException when the connection or transaction state is ineligible for a transaction attempt
     * @throws TransactionExecutionException            when the shared transaction attempt cannot confirm session, savepoint, or transaction settlement
     * @throws \PDOException                            when the database driver throws
     * @throws Throwable                                any throwable raised by `$validate` propagates unchanged; inspect {@see self::lastSettlement()} for confirmed cleanup state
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
            $tableReference = $this->tableReference();

            /** @var bool $updated */
            $updated = $attempt->runWithDecision(
                $this->pdo,
                function () use ($command, $validate, $tableReference): TransactionDecisionCommand {
                    $this->guardedExecutor->assertStrictSqlMode($this->pdo, 'updateValueGuarded');

                    $setting = $this->guardedExecutor->lockSettingByKey($this->pdo, $tableReference, $command->settingKey);
                    if ($setting === null) {
                        return TransactionDecisionCommand::discard(false);
                    }

                    $validate($setting);

                    $this->guardedExecutor->executeGuardedUpdate($this->pdo, $tableReference, $setting, $command->settingValue);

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

    /**
     * Returns the trusted backtick-quoted table reference for {@see PdoGuardedWriteExecutor}:
     * qualified with the constructor-validated `$schema` when provided, or the unqualified
     * `maa_settings_settings` table when `$schema` was omitted.
     */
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

    /**
     * Resolves the connection's active schema via `SELECT DATABASE()` on each unconfigured
     * `updateValue()` call without caching across calls.
     *
     * Verifies exact SQLSTATE `'00000'`, single-row EOF, cursor release, non-empty string result,
     * and {@see self::IDENTIFIER_PATTERN} syntax before returning.
     *
     * @throws SettingsStorageException when the probe statement/cursor fails, no active database is selected, or the name is not a supported SQL identifier
     */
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

    /**
     * Requires exact SQLSTATE `'00000'` after probe fetches so a non-throwing driver failure
     * raises {@see SettingsStorageException} rather than looking like EOF or absence.
     *
     * @throws SettingsStorageException when the statement did not complete with SQLSTATE `'00000'`
     */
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

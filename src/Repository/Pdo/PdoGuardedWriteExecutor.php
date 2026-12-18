<?php

declare(strict_types=1);

namespace Maatify\Settings\Repository\Pdo;

use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Exception\SettingsStorageException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Settings-owned guarded SQL steps executed inside a {@see \Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt}
 * callback for {@see PdoSettingCommandRepository::updateValueGuarded()}.
 *
 * @internal
 */
final readonly class PdoGuardedWriteExecutor
{
    public function __construct(
        private PdoSettingRowHydrator $hydrator = new PdoSettingRowHydrator(),
    ) {}

    /**
     * Verifies that the active PDO session has strict SQL mode (`STRICT_TRANS_TABLES` or
     * `STRICT_ALL_TABLES`) enabled without mutating session variables.
     *
     * Runs inside a {@see \Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt}
     * callback and performs no independent transaction or savepoint settlement. Checks exact
     * SQLSTATE `'00000'`, single-row EOF, and cursor release.
     *
     * @throws SettingsStorageException when the probe fails, returns an unexpected shape, or strict SQL mode is not active
     * @throws \PDOException            when the database driver throws
     */
    public function assertStrictSqlMode(PDO $pdo, string $operation): void
    {
        $stmt = $pdo->query('SELECT @@SESSION.sql_mode');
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

    /**
     * Acquires a row lock on the target setting using a locking current read (`SELECT ... FOR UPDATE`)
     * matched by `setting_key` under the column collation, inside an active shared transactional
     * callback.
     *
     * `$tableReference` must be a trusted generated SQL identifier produced by
     * {@see PdoSettingCommandRepository}; it is never raw user input. Performs no independent
     * settlement. Verifies exact SQLSTATE `'00000'`, single-row EOF, and cursor release, and
     * hydrates the locked row fail-closed via {@see PdoSettingRowHydrator::hydrateDetail()}.
     *
     * @return SettingDTO|null the locked setting, or `null` only on confirmed absence
     *
     * @throws SettingsStorageException when a statement/cursor check fails, more than one row matches, or the stored row is malformed
     * @throws \PDOException            when the database driver throws
     */
    public function lockSettingByKey(PDO $pdo, string $tableReference, string $settingKey): ?SettingDTO
    {
        $sql = sprintf(
            'SELECT `id`, `setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`, `created_at`, `updated_at`'
            . ' FROM %s WHERE `setting_key` = :setting_key FOR UPDATE',
            $tableReference,
        );

        $stmt = $pdo->prepare($sql);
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

    /**
     * Updates only `setting_value` on the previously locked row, guarded by `id`, `setting_key`,
     * `is_admin_editable`, and exact case-sensitive `value_type` comparison, inside an active
     * shared transactional callback.
     *
     * `$tableReference` must be a trusted generated SQL identifier produced by
     * {@see PdoSettingCommandRepository}. Performs no independent settlement. Returns normally when
     * one row is reported affected; when zero rows are reported affected, delegates to
     * {@see self::verifyNoOpReadback()} to confirm an identical-value no-op rather than a lost or
     * mutated row; any other row count fails closed as a write-guard contradiction.
     *
     * @throws SettingsStorageException when statement/cursor execution fails, the readback detects a contradiction, or rowCount is unexpected
     * @throws \PDOException            when the database driver throws (for example value length overflow in strict mode)
     */
    public function executeGuardedUpdate(PDO $pdo, string $tableReference, SettingDTO $locked, string $newValue): void
    {
        $sql = sprintf(
            'UPDATE %s SET `setting_value` = :setting_value'
            . ' WHERE `id` = :id'
            . ' AND `setting_key` = :setting_key'
            . ' AND `is_admin_editable` = :is_admin_editable'
            . ' AND CAST(`value_type` AS BINARY) = CAST(:value_type AS BINARY)',
            $tableReference,
        );

        $stmt = $pdo->prepare($sql);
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
            $this->verifyNoOpReadback($pdo, $tableReference, $locked, $newValue);

            return;
        }

        throw SettingsStorageException::writeGuardContradiction(
            'updateValueGuarded',
            'guarded UPDATE returned an unexpected row count (' . $affected . ')',
        );
    }

    /**
     * Confirms that a zero-row guarded `UPDATE` was a genuine identical-value no-op rather than a
     * missing or concurrently altered row, inside an active shared transactional callback.
     *
     * `$tableReference` must be a trusted generated SQL identifier produced by
     * {@see PdoSettingCommandRepository}. Performs no independent settlement. Uses a locking
     * current read (`SELECT ... WHERE id = :id FOR UPDATE`) so caller-owned `REPEATABLE READ`
     * transactions with an older MVCC snapshot inspect the current locked row rather than a stale
     * snapshot. Hydrates fail-closed and requires exact agreement on `id`, `setting_key`,
     * `is_admin_editable`, `value_type`, and `$expectedValue`.
     *
     * @throws SettingsStorageException when statement/cursor checks fail, the row is missing or duplicated, hydration fails, or any guarded predicate/value disagrees
     * @throws \PDOException            when the database driver throws
     */
    public function verifyNoOpReadback(PDO $pdo, string $tableReference, SettingDTO $locked, string $expectedValue): void
    {
        // Use a locking current read (FOR UPDATE) on the already-locked PK row so caller-owned
        // REPEATABLE READ transactions with an older MVCC snapshot read the current locked state
        // rather than a stale snapshot.
        $sql = sprintf(
            'SELECT `id`, `setting_key`, `setting_value`, `value_type`, `is_admin_editable`, `admin_note`, `created_at`, `updated_at`'
            . ' FROM %s WHERE `id` = :id FOR UPDATE',
            $tableReference,
        );

        $stmt = $pdo->prepare($sql);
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

    /**
     * Requires exact SQLSTATE `'00000'` after statement execution/fetches so non-throwing driver
     * failures raise {@see SettingsStorageException} instead of being misread as EOF or success.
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

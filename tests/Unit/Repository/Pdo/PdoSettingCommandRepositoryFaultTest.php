<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Repository\Pdo;

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Exception\SettingsStorageErrorCodeEnum;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\Pdo\PdoGuardedWriteExecutor;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit fault tests for settings-owned boundaries on {@see PdoSettingCommandRepository}.
 *
 * These tests intentionally exercise only settings-owned guards (error-mode gate, schema
 * resolution, constructor identifier validation, receipt reset). Actual shared persistence
 * execution (`PdoSafeMatchedMutationAttempt`, `PdoTransactionAttempt`) is verified against real
 * MariaDB in the Integration suite.
 */
final class PdoSettingCommandRepositoryFaultTest extends TestCase
{
    public function testLastSettlementIsNullBeforeAnyWrite(): void
    {
        $pdo = new FakeCommandPdo();
        $repo = new PdoSettingCommandRepository($pdo);

        self::assertNull($repo->lastSettlement());
    }

    public function testConstructorRejectsInvalidExplicitSchemaIdentifier(): void
    {
        $pdo = new FakeCommandPdo();

        $this->expectException(InvalidTransactionConfigurationException::class);

        new PdoSettingCommandRepository($pdo, 'bad-schema!');
    }

    public function testUpdateValueRefusesNonExceptionErrorModeBeforeAnySql(): void
    {
        foreach ([PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING, 'unexpected'] as $mode) {
            $pdo = new FakeCommandPdo(errorMode: $mode);
            $repo = new PdoSettingCommandRepository($pdo);

            try {
                $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
                self::fail('Expected SettingsStorageException.');
            } catch (SettingsStorageException $exception) {
                self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $exception->getErrorCode());
                self::assertSame(0, $pdo->queryCalls);
                self::assertSame(0, $pdo->prepareCalls);
                self::assertNull($repo->lastSettlement());
            }
        }
    }

    public function testUpdateValueGuardedRefusesNonExceptionErrorModeBeforeAnySql(): void
    {
        foreach ([PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING, null] as $mode) {
            $pdo = new FakeCommandPdo(errorMode: $mode);
            $repo = new PdoSettingCommandRepository($pdo);

            try {
                $repo->updateValueGuarded(
                    new UpdateSettingValueCommand('maintenance', '1'),
                    static function (SettingDTO $dto): void {
                        self::fail('Validation callback must not run before error-mode verification.');
                    },
                );
                self::fail('Expected SettingsStorageException.');
            } catch (SettingsStorageException $exception) {
                self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $exception->getErrorCode());
                self::assertSame(0, $pdo->queryCalls);
                self::assertSame(0, $pdo->prepareCalls);
                self::assertNull($repo->lastSettlement());
            }
        }
    }

    public function testUpdateValueFailsClosedWhenSelectDatabaseQueryReturnsFalse(): void
    {
        $pdo = new FakeCommandPdo(queryResult: false);
        $repo = new PdoSettingCommandRepository($pdo);

        try {
            $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $exception) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $exception->getErrorCode());
            self::assertNull($repo->lastSettlement());
        }
    }

    public function testUpdateValueFailsClosedWhenSelectDatabaseHasNonZeroSqlStateOnFetch(): void
    {
        $stmt = new FakeCommandStatement(rows: [], errorCode: 'HY000');
        $pdo = new FakeCommandPdo(queryResult: $stmt);
        $repo = new PdoSettingCommandRepository($pdo);

        try {
            $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $exception) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $exception->getErrorCode());
            self::assertTrue($stmt->closed);
        }
    }

    public function testUpdateValueFailsClosedWhenSelectDatabaseReturnsNullOrEmptyOrInvalidIdentifier(): void
    {
        foreach ([[null], [''], ['bad-db!'], [123]] as $row) {
            $stmt = new FakeCommandStatement(rows: [$row]);
            $pdo = new FakeCommandPdo(queryResult: $stmt);
            $repo = new PdoSettingCommandRepository($pdo);

            try {
                $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
                self::fail('Expected SettingsStorageException.');
            } catch (SettingsStorageException $exception) {
                self::assertSame(SettingsStorageErrorCodeEnum::SCHEMA_RESOLUTION_FAILED, $exception->getErrorCode());
                self::assertTrue($stmt->closed);
            }
        }
    }

    public function testUpdateValueFailsClosedWhenSelectDatabaseReturnsMoreThanOneRow(): void
    {
        $stmt = new FakeCommandStatement(rows: [['settings_db'], ['extra_db']]);
        $pdo = new FakeCommandPdo(queryResult: $stmt);
        $repo = new PdoSettingCommandRepository($pdo);

        try {
            $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $exception) {
            self::assertSame(SettingsStorageErrorCodeEnum::SCHEMA_RESOLUTION_FAILED, $exception->getErrorCode());
            self::assertTrue($stmt->closed);
        }
    }

    public function testUpdateValueFailsClosedWhenSelectDatabaseCloseCursorReturnsFalse(): void
    {
        $stmt = new FakeCommandStatement(rows: [['settings_db']], closeCursorResult: false);
        $pdo = new FakeCommandPdo(queryResult: $stmt);
        $repo = new PdoSettingCommandRepository($pdo);

        try {
            $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $exception) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $exception->getErrorCode());
            self::assertStringContainsString('closeCursor', $exception->getMessage());
        }
    }

    public function testUpdateValuePreservesOriginalPdoExceptionFromSelectDatabase(): void
    {
        $driverError = new PDOException('connection lost during SELECT DATABASE()');
        $pdo = new FakeCommandPdo(queryThrowable: $driverError);
        $repo = new PdoSettingCommandRepository($pdo);

        try {
            $repo->updateValue(new UpdateSettingValueCommand('maintenance', '1'));
            self::fail('Expected PDOException.');
        } catch (PDOException $caught) {
            self::assertSame($driverError, $caught);
            self::assertNull($repo->lastSettlement());
        }
    }

    public function testGuardedExecutorStrictSqlModeRejectsNonThrowingAndInvalidProbes(): void
    {
        $executor = new PdoGuardedWriteExecutor();

        // query() returns false
        try {
            $executor->assertStrictSqlMode(new FakeCommandPdo(queryResult: false), 'updateValueGuarded');
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // non-zero SQLSTATE on fetch
        try {
            $executor->assertStrictSqlMode(
                new FakeCommandPdo(queryResult: new FakeCommandStatement(rows: [], errorCode: 'HY000')),
                'updateValueGuarded',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // non-strict or non-string or extra row
        foreach ([[['']], [['NO_ENGINE_SUBSTITUTION']], [[123]], [['STRICT_TRANS_TABLES'], ['extra']]] as $rows) {
            try {
                $executor->assertStrictSqlMode(
                    new FakeCommandPdo(queryResult: new FakeCommandStatement(rows: $rows)),
                    'updateValueGuarded',
                );
                self::fail('Expected SettingsStorageException.');
            } catch (SettingsStorageException $e) {
                self::assertSame(SettingsStorageErrorCodeEnum::STRICT_SQL_MODE_REQUIRED, $e->getErrorCode());
            }
        }
    }

    public function testGuardedExecutorLockReadFailuresNeverReturnNullAsNotFound(): void
    {
        $executor = new PdoGuardedWriteExecutor();

        // prepare() returns false
        try {
            $executor->lockSettingByKey(new FakeCommandPdo(prepareResults: [false]), '`maa_settings_settings`', 'k');
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // execute() returns false
        $execFailStmt = new FakeCommandStatement(executeResult: false);
        try {
            $executor->lockSettingByKey(new FakeCommandPdo(prepareResults: [$execFailStmt]), '`maa_settings_settings`', 'k');
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
            self::assertTrue($execFailStmt->closed);
        }

        // fetch() returns false with non-zero SQLSTATE -> storage failure, NEVER null (not-found)
        $badFetchStmt = new FakeCommandStatement(rows: [], errorCode: 'HY000');
        try {
            $executor->lockSettingByKey(new FakeCommandPdo(prepareResults: [$badFetchStmt]), '`maa_settings_settings`', 'k');
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
            self::assertTrue($badFetchStmt->closed);
        }

        // >1 row returned for unique key -> contradiction
        $validRow = [
            'id' => 1,
            'setting_key' => 'k',
            'setting_value' => 'v',
            'value_type' => 'string',
            'is_admin_editable' => 1,
            'admin_note' => null,
            'created_at' => '2026-05-11 10:00:00',
            'updated_at' => '2026-05-11 10:00:00',
        ];
        try {
            $executor->lockSettingByKey(
                new FakeCommandPdo(prepareResults: [new FakeCommandStatement(rows: [$validRow, $validRow])]),
                '`maa_settings_settings`',
                'k',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // Malformed row hydration fails before validation with MALFORMED_ROW
        $malformedRow = $validRow;
        $malformedRow['is_admin_editable'] = 9;
        try {
            $executor->lockSettingByKey(
                new FakeCommandPdo(prepareResults: [new FakeCommandStatement(rows: [$malformedRow])]),
                '`maa_settings_settings`',
                'k',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::MALFORMED_ROW, $e->getErrorCode());
        }

        // closeCursor() returns false on normal empty read -> WRITE_EXECUTION_FAILED, NEVER null
        try {
            $executor->lockSettingByKey(
                new FakeCommandPdo(prepareResults: [new FakeCommandStatement(rows: [], closeCursorResult: false)]),
                '`maa_settings_settings`',
                'k',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testGuardedExecutorPreservesFirstThrowableWhenCloseCursorAlsoFails(): void
    {
        $executor = new PdoGuardedWriteExecutor();
        $firstFailure = new PDOException('driver read failure');
        $closeFailure = new RuntimeException('secondary closeCursor failure');

        $stmt = new FakeCommandStatement(
            executeThrowable: $firstFailure,
            closeCursorThrowable: $closeFailure,
        );

        try {
            $executor->lockSettingByKey(new FakeCommandPdo(prepareResults: [$stmt]), '`maa_settings_settings`', 'k');
            self::fail('Expected original PDOException.');
        } catch (PDOException $caught) {
            self::assertSame($firstFailure, $caught);
        }
    }

    public function testGuardedExecutorUpdateAndNoOpReadbackRejectFailuresAndContradictions(): void
    {
        $executor = new PdoGuardedWriteExecutor();
        $locked = new SettingDTO(1, 'k', '0', 'bool', true, null, '2026-05-11 10:00:00', '2026-05-11 10:00:00');

        // prepare() returns false
        try {
            $executor->executeGuardedUpdate(new FakeCommandPdo(prepareResults: [false]), '`maa_settings_settings`', $locked, '1');
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // bindValue() returns false
        try {
            $executor->executeGuardedUpdate(
                new FakeCommandPdo(prepareResults: [new FakeCommandStatement(bindResult: false)]),
                '`maa_settings_settings`',
                $locked,
                '1',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // execute() returns false
        try {
            $executor->executeGuardedUpdate(
                new FakeCommandPdo(prepareResults: [new FakeCommandStatement(executeResult: false)]),
                '`maa_settings_settings`',
                $locked,
                '1',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // Out-of-contract rowCount (e.g., 2) -> contradiction, never success
        try {
            $executor->executeGuardedUpdate(
                new FakeCommandPdo(prepareResults: [new FakeCommandStatement(rowCount: 2)]),
                '`maa_settings_settings`',
                $locked,
                '1',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // rowCount() === 0 and readback sees row disappeared -> contradiction
        try {
            $executor->executeGuardedUpdate(
                new FakeCommandPdo(prepareResults: [
                    new FakeCommandStatement(rowCount: 0),
                    new FakeCommandStatement(rows: []),
                ]),
                '`maa_settings_settings`',
                $locked,
                '0',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }

        // rowCount() === 0 and readback sees mismatched value_type (case mismatch) -> contradiction
        $mismatchedRow = [
            'id' => 1,
            'setting_key' => 'k',
            'setting_value' => '0',
            'value_type' => 'BOOL',
            'is_admin_editable' => 1,
            'admin_note' => null,
            'created_at' => '2026-05-11 10:00:00',
            'updated_at' => '2026-05-11 10:00:00',
        ];
        try {
            $executor->executeGuardedUpdate(
                new FakeCommandPdo(prepareResults: [
                    new FakeCommandStatement(rowCount: 0),
                    new FakeCommandStatement(rows: [$mismatchedRow]),
                ]),
                '`maa_settings_settings`',
                $locked,
                '0',
            );
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::WRITE_EXECUTION_FAILED, $e->getErrorCode());
        }
    }
}

/** @internal */
final class FakeCommandPdo extends PDO
{
    public int $queryCalls = 0;
    public int $prepareCalls = 0;
    private int $prepareIndex = 0;

    /** @param list<PDOStatement|false> $prepareResults */
    public function __construct(
        private readonly mixed $errorMode = PDO::ERRMODE_EXCEPTION,
        private readonly PDOStatement|false|null $queryResult = null,
        private readonly ?\Throwable $queryThrowable = null,
        private readonly array $prepareResults = [],
    ) {}

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_ERRMODE) {
            return $this->errorMode;
        }

        return null;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queryCalls++;

        if ($this->queryThrowable !== null) {
            throw $this->queryThrowable;
        }

        return $this->queryResult ?? false;
    }

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->prepareCalls++;

        if (array_key_exists($this->prepareIndex, $this->prepareResults)) {
            return $this->prepareResults[$this->prepareIndex++];
        }

        return false;
    }
}

/** @internal */
final class FakeCommandStatement extends PDOStatement
{
    private int $index = 0;
    public bool $closed = false;

    /** @param list<array<int|string, mixed>> $rows */
    public function __construct(
        private readonly array $rows = [],
        private readonly string $errorCode = '00000',
        private readonly bool $closeCursorResult = true,
        private readonly bool $executeResult = true,
        private readonly bool $bindResult = true,
        private readonly int $rowCount = 0,
        private readonly ?\Throwable $executeThrowable = null,
        private readonly ?\Throwable $closeCursorThrowable = null,
    ) {}

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        return $this->bindResult;
    }

    /** @param array<int|string, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        if ($this->executeThrowable !== null) {
            throw $this->executeThrowable;
        }

        return $this->executeResult;
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (! array_key_exists($this->index, $this->rows)) {
            return false;
        }

        return $this->rows[$this->index++];
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function closeCursor(): bool
    {
        $this->closed = true;

        if ($this->closeCursorThrowable !== null) {
            throw $this->closeCursorThrowable;
        }

        return $this->closeCursorResult;
    }
}

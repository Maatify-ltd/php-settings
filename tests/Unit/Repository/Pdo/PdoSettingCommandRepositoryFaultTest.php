<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Repository\Pdo;

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\Exception\SettingsStorageErrorCodeEnum;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Management\Command\UpdateSettingValueCommand;
use Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;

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
}

/** @internal */
final class FakeCommandPdo extends PDO
{
    public int $queryCalls = 0;
    public int $prepareCalls = 0;

    public function __construct(
        private readonly mixed $errorMode = PDO::ERRMODE_EXCEPTION,
        private readonly PDOStatement|false|null $queryResult = null,
        private readonly ?\Throwable $queryThrowable = null,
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
    ) {}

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

        return $this->closeCursorResult;
    }
}

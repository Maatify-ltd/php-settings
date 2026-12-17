<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Repository\Pdo;

use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\Settings\Consumer\Service\SettingValueService;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsStorageErrorCodeEnum;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Boundary fault-injection tests for {@see PdoSettingQueryRepository}: verifies fail-closed
 * handling of non-exception PDO modes, non-throwing statement failures, malformed stored rows,
 * pagination preconditions, and unchanged propagation of PDO/shared-persistence exceptions.
 */
final class PdoSettingQueryRepositoryFaultTest extends TestCase
{
    /** @return array<string, array{mixed}> */
    public static function invalidErrorModes(): array
    {
        return [
            'silent' => [PDO::ERRMODE_SILENT],
            'warning' => [PDO::ERRMODE_WARNING],
            'unverifiable_false' => [false],
            'unverifiable_null' => [null],
        ];
    }

    #[DataProvider('invalidErrorModes')]
    public function testDirectAndListReadsRejectNonExceptionErrorModeBeforeAnySql(mixed $mode): void
    {
        $pdo = new FaultInjectingPdo($mode);
        $repo = new PdoSettingQueryRepository($pdo);

        foreach ([
            static fn() => $repo->findByKey('maintenance'),
            static fn() => $repo->list(1, 10, null, []),
            static fn() => $repo->listAsKeyValue(),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expected SettingsStorageException for unsupported PDO error mode.');
            } catch (SettingsStorageException $e) {
                self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $e->getErrorCode());
            }
        }

        self::assertSame(0, $pdo->sqlCalls, 'No SQL may run when PDO error mode is not ERRMODE_EXCEPTION.');
        self::assertFalse($pdo->setAttributeCalled, 'Repository must not mutate caller PDO attributes.');
    }

    public function testErrorModeChangedAfterConstructionIsRejectedBeforeSql(): void
    {
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION);
        $repo = new PdoSettingQueryRepository($pdo);

        $pdo->errorMode = PDO::ERRMODE_SILENT;

        try {
            $repo->findByKey('maintenance');
            self::fail('Expected SettingsStorageException after error mode changed to silent.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $e->getErrorCode());
        }

        self::assertSame(0, $pdo->sqlCalls);
    }

    public function testFindByKeyFailsClosedWhenPrepareReturnsFalse(): void
    {
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: false);
        $repo = new PdoSettingQueryRepository($pdo);
        $service = new SettingValueService($repo);

        try {
            $service->getOrDefault('maintenance', 'fallback');
            self::fail('Storage failure must not fall back to default.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testFindByKeyFailsClosedWhenExecuteReturnsFalse(): void
    {
        $stmt = new FaultInjectingStatement(executeReturn: false);
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);
        $service = new SettingValueService($repo);

        try {
            $service->getOrDefault('maintenance', 'fallback');
            self::fail('Execute failure must not fall back to default.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testFindByKeyFailsClosedWhenFetchReturnsFalseWithErrorCode(): void
    {
        $stmt = new FaultInjectingStatement(executeReturn: true, fetchReturn: false, errorCode: 'HY000');
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);
        $service = new SettingValueService($repo);

        try {
            $service->getOrDefault('maintenance', 'fallback');
            self::fail('Fetch error status must not be treated as missing key.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    /** @return array<string, array{string|null}> */
    public static function unconfirmedSqlStates(): array
    {
        return [
            'null_sqlstate' => [null],
            'empty_sqlstate' => [''],
        ];
    }

    #[DataProvider('unconfirmedSqlStates')]
    public function testFindByKeyFailsClosedWhenFetchReturnsFalseWithUnconfirmedSqlState(?string $errorCode): void
    {
        $stmt = new FaultInjectingStatement(executeReturn: true, fetchReturn: false, errorCode: $errorCode);
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);
        $service = new SettingValueService($repo);

        try {
            $service->getOrDefault('maintenance', 'fallback');
            self::fail('False fetch without SQLSTATE 00000 must not fall back to default.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testFindByKeyFailsClosedWhenValidRowHasErrorSqlState(): void
    {
        $stmt = new FaultInjectingStatement(
            executeReturn: true,
            fetchReturn: [
                'id' => 1,
                'setting_key' => 'maintenance',
                'setting_value' => '0',
                'value_type' => 'bool',
                'is_admin_editable' => 1,
                'admin_note' => null,
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ],
            errorCode: 'HY000',
        );
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->findByKey('maintenance');
            self::fail('A row returned with non-success SQLSTATE must not succeed.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testFindByKeyReturnsNullOnlyOnSuccessfulEmptyFetch(): void
    {
        $stmt = new FaultInjectingStatement(executeReturn: true, fetchReturn: false, errorCode: '00000');
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);
        $service = new SettingValueService($repo);

        self::assertNull($repo->findByKey('missing'));
        self::assertSame('fallback', $service->getOrDefault('missing', 'fallback'));
    }

    public function testFindByKeyPropagatesOriginalPdoExceptionUnchanged(): void
    {
        $original = new PDOException('connection lost');
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareException: $original);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->findByKey('maintenance');
            self::fail('Expected original PDOException.');
        } catch (PDOException $e) {
            self::assertSame($original, $e);
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function malformedDetailRows(): array
    {
        $valid = [
            'id' => 1,
            'setting_key' => 'secret_token',
            'setting_value' => 'SUPER_SECRET_VALUE_XYZ',
            'value_type' => 'string',
            'is_admin_editable' => 1,
            'admin_note' => null,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];

        $without = static function (string $key) use ($valid): array {
            $copy = $valid;
            unset($copy[$key]);
            return $copy;
        };

        $with = static function (string $key, mixed $value) use ($valid): array {
            $copy = $valid;
            $copy[$key] = $value;
            return $copy;
        };

        return [
            'missing_id' => [$without('id')],
            'missing_setting_key' => [$without('setting_key')],
            'missing_setting_value' => [$without('setting_value')],
            'missing_value_type' => [$without('value_type')],
            'missing_is_admin_editable' => [$without('is_admin_editable')],
            'missing_nullable_admin_note' => [$without('admin_note')],
            'missing_created_at' => [$without('created_at')],
            'missing_updated_at' => [$without('updated_at')],
            'negative_id_int' => [$with('id', -1)],
            'overflow_id_int' => [$with('id', 4294967296)],
            'overflow_id_string' => [$with('id', '4294967296')],
            'huge_id_string' => [$with('id', '99999999999999999999999999')],
            'non_decimal_id_string' => [$with('id', '1abc')],
            'float_id' => [$with('id', 1.5)],
            'null_id' => [$with('id', null)],
            'bool_is_admin_editable_true' => [$with('is_admin_editable', true)],
            'bool_is_admin_editable_false' => [$with('is_admin_editable', false)],
            'int_two_is_admin_editable' => [$with('is_admin_editable', 2)],
            'string_two_is_admin_editable' => [$with('is_admin_editable', '2')],
            'string_leading_zero_is_admin_editable' => [$with('is_admin_editable', '01')],
            'string_true_is_admin_editable' => [$with('is_admin_editable', 'true')],
            'null_is_admin_editable' => [$with('is_admin_editable', null)],
            'non_string_admin_note' => [$with('admin_note', 123)],
            'non_string_setting_key' => [$with('setting_key', 123)],
            'null_setting_value' => [$with('setting_value', null)],
            'null_value_type' => [$with('value_type', null)],
            'null_created_at' => [$with('created_at', null)],
            'null_updated_at' => [$with('updated_at', null)],
        ];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('malformedDetailRows')]
    public function testFindByKeyRejectsMalformedStoredRowWithoutLeakingSecretValue(array $row): void
    {
        $stmt = new FaultInjectingStatement(executeReturn: true, fetchReturn: $row, errorCode: '00000');
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);
        $service = new SettingValueService($repo);

        try {
            $service->getOrDefault('secret_token', 'fallback');
            self::fail('Malformed row must raise SettingsStorageException and never fall back.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::MALFORMED_ROW, $e->getErrorCode());
            self::assertStringNotContainsString('SUPER_SECRET_VALUE_XYZ', $e->getMessage());
        }
    }

    public function testFindByKeyAcceptsValidBoundaryValuesIncludingCustomTypeAndEmptyString(): void
    {
        $row = [
            'id' => '4294967295',
            'setting_key' => 'custom_key',
            'setting_value' => '',
            'value_type' => 'custom_json',
            'is_admin_editable' => '0',
            'admin_note' => null,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
        $stmt = new FaultInjectingStatement(executeReturn: true, fetchReturn: $row, errorCode: '00000');
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);

        $dto = $repo->findByKey('custom_key');

        self::assertNotNull($dto);
        self::assertSame(4294967295, $dto->id);
        self::assertSame('', $dto->settingValue);
        self::assertSame('custom_json', $dto->valueType);
        self::assertFalse($dto->isAdminEditable);
        self::assertNull($dto->adminNote);
    }

    public function testListAsKeyValueFailsClosedWhenQueryReturnsFalse(): void
    {
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryReturn: false);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->listAsKeyValue();
            self::fail('Expected SettingsStorageException.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testListAsKeyValueFailsClosedWhenFetchAllLeavesErrorCode(): void
    {
        $stmt = new FaultInjectingStatement(fetchAllReturn: [], errorCode: 'HY000');
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->listAsKeyValue();
            self::fail('Expected SettingsStorageException on fetchAll error status.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    #[DataProvider('unconfirmedSqlStates')]
    public function testListAsKeyValueFailsClosedWhenEmptyFetchAllHasUnconfirmedSqlState(?string $errorCode): void
    {
        $stmt = new FaultInjectingStatement(fetchAllReturn: [], errorCode: $errorCode);
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->listAsKeyValue();
            self::fail('Empty fetchAll without SQLSTATE 00000 must not return an empty map.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testListAsKeyValueFailsClosedWhenNonEmptyFetchAllHasErrorSqlState(): void
    {
        $stmt = new FaultInjectingStatement(
            fetchAllReturn: [
                ['setting_key' => 'maintenance', 'setting_value' => '0'],
            ],
            errorCode: 'HY000',
        );
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->listAsKeyValue();
            self::fail('Non-empty fetchAll with non-success SQLSTATE must not return a map.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::READ_EXECUTION_FAILED, $e->getErrorCode());
        }
    }

    public function testListAsKeyValueReturnsEmptyAndNonEmptyMapsWithSuccessSqlState(): void
    {
        $emptyStmt = new FaultInjectingStatement(fetchAllReturn: [], errorCode: '00000');
        $emptyRepo = new PdoSettingQueryRepository(new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryReturn: $emptyStmt));
        self::assertSame([], $emptyRepo->listAsKeyValue());

        $populatedStmt = new FaultInjectingStatement(
            fetchAllReturn: [
                ['setting_key' => 'maintenance', 'setting_value' => '0'],
                ['setting_key' => 'page_size', 'setting_value' => '25'],
            ],
            errorCode: '00000',
        );
        $populatedRepo = new PdoSettingQueryRepository(new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryReturn: $populatedStmt));
        self::assertSame(['maintenance' => '0', 'page_size' => '25'], $populatedRepo->listAsKeyValue());
    }

    public function testListAsKeyValueRejectsMalformedRowInsteadOfSkipping(): void
    {
        $stmt = new FaultInjectingStatement(
            fetchAllReturn: [
                ['setting_key' => 'good', 'setting_value' => '1'],
                ['setting_key' => 'bad', 'setting_value' => null],
            ],
            errorCode: '00000',
        );
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryReturn: $stmt);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->listAsKeyValue();
            self::fail('Malformed row must not be silently skipped.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::MALFORMED_ROW, $e->getErrorCode());
        }
    }

    public function testListAsKeyValuePropagatesOriginalPdoExceptionUnchanged(): void
    {
        $original = new PDOException('query failed');
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, queryException: $original);
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->listAsKeyValue();
            self::fail('Expected original PDOException.');
        } catch (PDOException $e) {
            self::assertSame($original, $e);
        }
    }

    public function testListRejectsInvalidPageAndPerPageBeforeAnySql(): void
    {
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION);
        $repo = new PdoSettingQueryRepository($pdo);

        foreach ([
            [0, 10],
            [-5, 10],
            [1, 0],
            [1, -2],
        ] as [$page, $perPage]) {
            try {
                $repo->list($page, $perPage, null, []);
                self::fail("Expected SettingsInvalidArgumentException for page={$page}, perPage={$perPage}.");
            } catch (SettingsInvalidArgumentException) {
                // expected
            }
        }

        self::assertSame(0, $pdo->sqlCalls, 'Invalid pagination preconditions must fail before any SQL.');
    }

    public function testListPropagatesSharedPaginationExecutionExceptionUnchanged(): void
    {
        $pdo = new FaultInjectingPdo(PDO::ERRMODE_EXCEPTION, prepareReturn: false);
        $repo = new PdoSettingQueryRepository($pdo);

        $this->expectException(PaginationExecutionException::class);

        $repo->list(1, 10, null, []);
    }

    public function testListPropagatesMapperMalformedRowExceptionUnchanged(): void
    {
        $countStmt = new FaultInjectingStatement(
            executeReturn: true,
            fetchSequence: [['cnt' => 1], false],
            columnCount: 1,
            errorCode: '00000',
        );
        $filteredStmt = new FaultInjectingStatement(
            executeReturn: true,
            fetchSequence: [['cnt' => 1], false],
            columnCount: 1,
            errorCode: '00000',
        );
        $dataStmt = new FaultInjectingStatement(
            executeReturn: true,
            fetchSequence: [[
                'id' => 1,
                'setting_key' => 'k',
                'setting_value' => 'v',
                'value_type' => 'string',
                'is_admin_editable' => 2, // invalid boolean
                'admin_note' => null,
                'updated_at' => '2026-01-01 00:00:00',
            ], false],
            errorCode: '00000',
        );

        $pdo = new FaultInjectingPdo(
            PDO::ERRMODE_EXCEPTION,
            prepareQueue: [$countStmt, $filteredStmt, $dataStmt],
        );
        $repo = new PdoSettingQueryRepository($pdo);

        try {
            $repo->list(1, 10, null, []);
            self::fail('Expected SettingsStorageException from mapper to propagate unchanged.');
        } catch (SettingsStorageException $e) {
            self::assertSame(SettingsStorageErrorCodeEnum::MALFORMED_ROW, $e->getErrorCode());
        }
    }
}

/** @internal */
final class FaultInjectingPdo extends PDO
{
    public int $sqlCalls = 0;
    public bool $setAttributeCalled = false;

    /**
     * @param list<PDOStatement|false> $prepareQueue
     */
    public function __construct(
        public mixed $errorMode,
        private readonly PDOStatement|false|null $prepareReturn = null,
        private readonly ?PDOException $prepareException = null,
        private readonly PDOStatement|false|null $queryReturn = null,
        private readonly ?PDOException $queryException = null,
        private array $prepareQueue = [],
    ) {
        // Deliberately skip parent::__construct() so no live DB is touched in unit fault injection.
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_ERRMODE) {
            return $this->errorMode;
        }

        return null;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->setAttributeCalled = true;
        return true;
    }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->sqlCalls;
        if ($this->prepareException !== null) {
            throw $this->prepareException;
        }
        if ($this->prepareQueue !== []) {
            return array_shift($this->prepareQueue);
        }

        return $this->prepareReturn ?? false;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        ++$this->sqlCalls;
        if ($this->queryException !== null) {
            throw $this->queryException;
        }

        return $this->queryReturn ?? false;
    }
}

/** @internal */
final class FaultInjectingStatement extends PDOStatement
{
    /**
     * @param list<array<string, mixed>|false> $fetchSequence
     * @param list<array<string, mixed>> $fetchAllReturn
     */
    public function __construct(
        private readonly bool $executeReturn = true,
        private readonly mixed $fetchReturn = false,
        private readonly array $fetchAllReturn = [],
        private readonly ?string $errorCode = '00000',
        private array $fetchSequence = [],
        private readonly int $columnCount = 0,
    ) {}

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        return true;
    }

    /** @param array<mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        return $this->executeReturn;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($this->fetchSequence !== []) {
            return array_shift($this->fetchSequence);
        }

        return $this->fetchReturn;
    }

    /** @return array<int, mixed> */
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->fetchAllReturn;
    }

    public function columnCount(): int
    {
        return $this->columnCount;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}

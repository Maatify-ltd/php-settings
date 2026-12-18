<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration\Repository\Pdo;

use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\DTO\SettingListItemDTO;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Exception\SettingsStorageErrorCodeEnum;
use Maatify\Settings\Exception\SettingsStorageException;
use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;
use Maatify\Settings\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PDOException;

final class PdoSettingQueryRepositoryTest extends MariaDbTestCase
{
    private PdoSettingQueryRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed('maintenance', '0', 'bool', true, 'App maintenance mode');
        $this->seed('page_size', '1', 'int', true, 'Page size');
        $this->seed('system_id', '123', 'int', false, 'System identifier');
        $this->seed('app_name', 'MyApp', 'string', true, 'Application name');

        $this->repository = new PdoSettingQueryRepository($this->pdo);
    }

    public function testFindByKeyFound(): void
    {
        $result = $this->repository->findByKey('maintenance');

        self::assertInstanceOf(SettingDTO::class, $result);
        self::assertSame('maintenance', $result->settingKey);
        self::assertSame('0', $result->settingValue);
        self::assertSame('bool', $result->valueType);
        self::assertTrue($result->isAdminEditable);
    }

    public function testFindByKeyNotFound(): void
    {
        $result = $this->repository->findByKey('unknown_key');

        self::assertNull($result);
    }

    public function testFindByKeyNonEditable(): void
    {
        $result = $this->repository->findByKey('system_id');

        self::assertInstanceOf(SettingDTO::class, $result);
        self::assertFalse($result->isAdminEditable);
    }

    public function testListAllSettingsInIdAscendingOrderWithExactShape(): void
    {
        $result = $this->repository->list(1, 10, null, []);

        self::assertSame(['data', 'pagination'], array_keys($result));
        self::assertSame(['page', 'per_page', 'total', 'filtered'], array_keys($result['pagination']));
        self::assertCount(4, $result['data']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(4, $result['pagination']['filtered']);
        self::assertSame(
            ['id', 'setting_key', 'setting_value', 'value_type', 'is_admin_editable', 'admin_note', 'updated_at'],
            array_keys((array) $result['data'][0]->jsonSerialize()),
        );

        $ids = array_map(static fn(SettingListItemDTO $item): int => $item->id, $result['data']);
        $sortedIds = $ids;
        sort($sortedIds);
        self::assertSame($sortedIds, $ids, 'Rows must be ordered by id ASC.');
        self::assertSame(['maintenance', 'page_size', 'system_id', 'app_name'], array_map(
            static fn(SettingListItemDTO $item): string => $item->settingKey,
            $result['data'],
        ));
    }

    public function testListWithGlobalSearch(): void
    {
        $result = $this->repository->list(1, 10, 'maintenance', []);

        self::assertCount(1, $result['data']);
        self::assertSame('maintenance', $result['data'][0]->settingKey);
        self::assertSame(1, $result['pagination']['filtered']);
        self::assertSame(4, $result['pagination']['total']);
    }

    public function testListWithAdminEditableFilter(): void
    {
        $result = $this->repository->list(1, 10, null, ['is_admin_editable' => 1]);

        self::assertCount(3, $result['data']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(3, $result['pagination']['filtered']);
    }

    public function testListWithValueTypeFilter(): void
    {
        $result = $this->repository->list(1, 10, null, ['value_type' => 'int']);

        self::assertCount(2, $result['data']);
        self::assertSame(2, $result['pagination']['filtered']);
    }

    public function testListWithIdAndAdminNoteFiltersAndCombinedAndFilters(): void
    {
        $target = $this->repository->findByKey('system_id');
        self::assertNotNull($target);

        $byId = $this->repository->list(1, 10, null, ['id' => $target->id]);
        self::assertCount(1, $byId['data']);
        self::assertSame('system_id', $byId['data'][0]->settingKey);
        self::assertSame(4, $byId['pagination']['total']);
        self::assertSame(1, $byId['pagination']['filtered']);

        $byNote = $this->repository->list(1, 10, null, ['admin_note' => 'identifier']);
        self::assertCount(1, $byNote['data']);
        self::assertSame('system_id', $byNote['data'][0]->settingKey);

        $combined = $this->repository->list(1, 10, null, [
            'value_type' => 'int',
            'is_admin_editable' => 1,
        ]);
        self::assertCount(1, $combined['data']);
        self::assertSame('page_size', $combined['data'][0]->settingKey);
        self::assertSame(4, $combined['pagination']['total']);
        self::assertSame(1, $combined['pagination']['filtered']);
    }

    public function testListPagination(): void
    {
        $result = $this->repository->list(1, 2, null, []);

        self::assertCount(2, $result['data']);
        self::assertSame(['maintenance', 'page_size'], array_map(
            static fn(SettingListItemDTO $item): string => $item->settingKey,
            $result['data'],
        ));
        self::assertSame(1, $result['pagination']['page']);
        self::assertSame(2, $result['pagination']['per_page']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(4, $result['pagination']['filtered']);
    }

    public function testListSecondPage(): void
    {
        $result = $this->repository->list(2, 2, null, []);

        self::assertCount(2, $result['data']);
        self::assertSame(['system_id', 'app_name'], array_map(
            static fn(SettingListItemDTO $item): string => $item->settingKey,
            $result['data'],
        ));
        self::assertSame(2, $result['pagination']['page']);
        self::assertSame(2, $result['pagination']['per_page']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(4, $result['pagination']['filtered']);
    }

    public function testListAsKeyValue(): void
    {
        $result = $this->repository->listAsKeyValue();

        self::assertSame('0', $result['maintenance']);
        self::assertSame('1', $result['page_size']);
        self::assertSame('123', $result['system_id']);
        self::assertSame('MyApp', $result['app_name']);
    }

    public function testNumericStringKeysFollowNativePhpArrayKeySemanticsInListAsKeyValueWhileFindByKeyPreservesStrings(): void
    {
        $this->seed('1', 'canonical-one', 'string', true, 'Canonical integer string key');
        $this->seed('01', 'leading-zero-one', 'string', true, 'Non-canonical numeric string key');

        $map = $this->repository->listAsKeyValue();
        $keys = array_keys($map);

        self::assertTrue(in_array(1, $keys, true), 'Canonical integer string key "1" becomes int key 1 in PHP arrays.');
        self::assertFalse(in_array('1', $keys, true));
        self::assertTrue(in_array('01', $keys, true), 'Non-canonical numeric string key "01" remains string key "01".');
        self::assertSame('canonical-one', $map[1]);
        self::assertSame('leading-zero-one', $map['01']);

        $one = $this->repository->findByKey('1');
        $zeroOne = $this->repository->findByKey('01');

        self::assertInstanceOf(SettingDTO::class, $one);
        self::assertSame('1', $one->settingKey);
        self::assertSame('canonical-one', $one->settingValue);

        self::assertInstanceOf(SettingDTO::class, $zeroOne);
        self::assertSame('01', $zeroOne->settingKey);
        self::assertSame('leading-zero-one', $zeroOne->settingValue);
    }

    public function testEmptyTableReturnsEmptyKeyValueMapAndNullOnFindByKey(): void
    {
        $this->pdo->exec('DELETE FROM `maa_settings_settings`');

        self::assertSame([], $this->repository->listAsKeyValue());
        self::assertNull($this->repository->findByKey('maintenance'));
    }

    public function testKeyLookupIsCaseInsensitiveUnderTheShippedCollation(): void
    {
        self::assertSame('maintenance', $this->repository->findByKey('MAINTENANCE')?->settingKey);
    }

    public function testTheKeyFilterIsASubstringMatchAndUnknownFiltersAreIgnored(): void
    {
        $byKey = $this->repository->list(1, 10, null, ['key' => 'ain']);
        self::assertCount(1, $byKey['data']);
        self::assertSame('maintenance', $byKey['data'][0]->settingKey);

        $unknown = $this->repository->list(1, 10, null, ['no_such_filter' => 'x']);
        self::assertCount(4, $unknown['data']);
        self::assertSame(4, $unknown['pagination']['filtered']);
    }

    public function testASearchWildcardTypedByTheCallerIsNotEscaped(): void
    {
        $result = $this->repository->list(1, 10, '%', []);

        self::assertSame(4, $result['pagination']['filtered']);
    }

    public function testAPageBeyondTheEndIsEmptyButKeepsRequestedPageAndCounts(): void
    {
        $result = $this->repository->list(99, 10, null, []);

        self::assertSame([], $result['data']);
        self::assertSame(99, $result['pagination']['page']);
        self::assertSame(10, $result['pagination']['per_page']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(4, $result['pagination']['filtered']);
    }

    public function testZeroFilteredPreservesTotalOnPageOneAndPageBeyondOne(): void
    {
        $pageOne = $this->repository->list(1, 10, 'no_match_anywhere', []);
        self::assertSame([], $pageOne['data']);
        self::assertSame(['page' => 1, 'per_page' => 10, 'total' => 4, 'filtered' => 0], $pageOne['pagination']);

        $pageThree = $this->repository->list(3, 10, 'no_match_anywhere', []);
        self::assertSame([], $pageThree['data']);
        self::assertSame(['page' => 3, 'per_page' => 10, 'total' => 4, 'filtered' => 0], $pageThree['pagination']);
    }

    public function testPositivePerPageAboveTwoHundredIsNotSilentlyClamped(): void
    {
        $result = $this->repository->list(1, 250, null, []);

        self::assertCount(4, $result['data']);
        self::assertSame(250, $result['pagination']['per_page']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(4, $result['pagination']['filtered']);
    }

    public function testPageOrPerPageBelowOneIsRejectedBeforeSql(): void
    {
        foreach ([[0, 10], [-1, 10], [1, 0], [1, -5]] as [$page, $perPage]) {
            try {
                $this->repository->list($page, $perPage, null, []);
                self::fail("Expected SettingsInvalidArgumentException for page={$page}, perPage={$perPage}.");
            } catch (SettingsInvalidArgumentException $e) {
                self::assertSame(400, $e->getHttpStatus());
            }
        }
    }

    public function testMissingTableInExceptionModePropagatesPdoExceptionUnchanged(): void
    {
        $this->pdo->exec('DROP TABLE `maa_settings_settings`');

        foreach ([
            fn() => $this->repository->findByKey('maintenance'),
            fn() => $this->repository->list(1, 10, null, []),
            fn() => $this->repository->listAsKeyValue(),
        ] as $operation) {
            try {
                $operation();
                self::fail('Missing table in ERRMODE_EXCEPTION must raise PDOException.');
            } catch (PDOException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testNonExceptionModesChangedAfterConstructionAreRejectedBeforeSqlWithoutMutatingAttribute(): void
    {
        foreach ([PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING] as $mode) {
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);

            try {
                foreach ([
                    fn() => $this->repository->findByKey('maintenance'),
                    fn() => $this->repository->list(1, 10, null, []),
                    fn() => $this->repository->listAsKeyValue(),
                ] as $operation) {
                    try {
                        $operation();
                        self::fail('Non-exception PDO mode must be rejected before SQL.');
                    } catch (SettingsStorageException $e) {
                        self::assertSame(SettingsStorageErrorCodeEnum::PDO_ERROR_MODE_REQUIRED, $e->getErrorCode());
                    }
                }

                self::assertSame($mode, $this->pdo->getAttribute(PDO::ATTR_ERRMODE), 'Repository must not mutate caller PDO error mode.');
            } finally {
                $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }
        }
    }

    public function testCallerOwnedTransactionRemainsActiveAndUnmodifiedAndNoTransactionIsStartedInAutocommit(): void
    {
        self::assertFalse($this->pdo->inTransaction());
        $this->repository->list(1, 10, null, []);
        self::assertFalse($this->pdo->inTransaction(), 'Autocommit reads must not open a transaction.');

        $this->pdo->beginTransaction();
        try {
            $this->seed('tx_only', 'yes', 'string', true, 'Uncommitted row');

            self::assertTrue($this->pdo->inTransaction());
            $found = $this->repository->findByKey('tx_only');
            self::assertNotNull($found);
            self::assertSame('yes', $found->settingValue);

            $page = $this->repository->list(1, 10, null, []);
            self::assertSame(5, $page['pagination']['total']);

            $map = $this->repository->listAsKeyValue();
            self::assertSame('yes', $map['tx_only']);

            self::assertTrue($this->pdo->inTransaction(), 'Caller transaction must remain active.');
            $this->pdo->rollBack();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }

        self::assertNull($this->repository->findByKey('tx_only'), 'Caller rollback must revert uncommitted state.');
    }

    public function testAWhitespaceOnlySearchAppliesNoSearchForThePdoRepository(): void
    {
        $result = $this->repository->list(1, 10, '   ', []);

        self::assertSame(4, $result['pagination']['filtered']);
        self::assertCount(4, $result['data']);
    }

    public function testTheGlobalSearchCoversTheKeyAndTheAdministratorNoteForThePdoRepository(): void
    {
        $byNote = $this->repository->list(1, 10, 'Application name', []);

        self::assertCount(1, $byNote['data']);
        self::assertSame('app_name', $byNote['data'][0]->settingKey);
        self::assertSame(0, $this->repository->list(1, 10, 'MyApp', [])['pagination']['filtered'], 'The stored value is not searched.');
    }
}

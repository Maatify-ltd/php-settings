<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration\Repository\Pdo;

use Maatify\Settings\Repository\Pdo\PdoSettingQueryRepository;
use Maatify\Settings\DTO\SettingDTO;
use Maatify\Settings\DTO\SettingListItemDTO;
use Maatify\Settings\Exception\SettingsExceptionInterface;
use PDO;
use Maatify\Settings\Tests\Integration\Support\MariaDbTestCase;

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

    public function testListAllSettings(): void
    {
        $result = $this->repository->list(1, 10, null, []);

        self::assertArrayHasKey('data', $result);
        self::assertArrayHasKey('pagination', $result);
        self::assertCount(4, $result['data']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(4, $result['pagination']['filtered']);
    }

    public function testListWithGlobalSearch(): void
    {
        $result = $this->repository->list(1, 10, 'maintenance', []);

        self::assertCount(1, $result['data']);
        self::assertSame('maintenance', $result['data'][0]->settingKey);
        self::assertSame(1, $result['pagination']['filtered']);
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

    public function testListPagination(): void
    {
        $result = $this->repository->list(1, 2, null, []);

        self::assertCount(2, $result['data']);
        self::assertSame(1, $result['pagination']['page']);
        self::assertSame(2, $result['pagination']['per_page']);
        self::assertSame(4, $result['pagination']['total']);
        self::assertSame(4, $result['pagination']['filtered']);
    }

    public function testListSecondPage(): void
    {
        $result = $this->repository->list(2, 2, null, []);

        self::assertCount(2, $result['data']);
        self::assertSame(2, $result['pagination']['page']);
    }

    public function testListAsKeyValue(): void
    {
        $result = $this->repository->listAsKeyValue();

        self::assertSame('0', $result['maintenance']);
        self::assertSame('1', $result['page_size']);
        self::assertSame('123', $result['system_id']);
        self::assertSame('MyApp', $result['app_name']);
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

    public function testAPageBeyondTheEndIsEmptyButKeepsTheCounts(): void
    {
        $result = $this->repository->list(99, 10, null, []);

        self::assertSame([], $result['data']);
        self::assertSame(4, $result['pagination']['total']);
    }

    public function testAPageBelowOneIsRejectedByTheDatabase(): void
    {
        $this->expectException(\PDOException::class);

        $this->repository->list(0, 10, null, []);
    }

    public function testAFailedStatementOnASilentConnectionRaisesARuntimeExceptionThatIsNotAPackageMarker(): void
    {
        $this->pdo->exec('DROP TABLE `maa_settings_settings`');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        try {
            foreach ([
                fn() => $this->repository->list(1, 10, null, []),
                fn() => $this->repository->listAsKeyValue(),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('A failed statement must raise an exception.');
                } catch (\RuntimeException $e) {
                    self::assertNotInstanceOf(SettingsExceptionInterface::class, $e);
                }
            }
        } finally {
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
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

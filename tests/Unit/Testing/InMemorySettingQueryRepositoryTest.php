<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Testing;

use LogicException;
use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Testing\InMemorySettingQueryRepository;
use PHPUnit\Framework\TestCase;

final class InMemorySettingQueryRepositoryTest extends TestCase
{
    private InMemorySettingQueryRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemorySettingQueryRepository(['a_one' => '1', 'a_two' => '2', 'b_three' => '3']);
    }

    public function testFindByKey(): void
    {
        self::assertSame('2', $this->repository->findByKey('a_two')?->settingValue);
        self::assertNull($this->repository->findByKey('missing'));
    }

    public function testListAsKeyValue(): void
    {
        self::assertSame(['a_one' => '1', 'a_two' => '2', 'b_three' => '3'], $this->repository->listAsKeyValue());
    }

    public function testListPaginates(): void
    {
        $page = $this->repository->list(2, 2, null, []);

        self::assertCount(1, $page['data']);
        self::assertSame('b_three', $page['data'][0]->settingKey);
        self::assertSame(['page' => 2, 'per_page' => 2, 'total' => 3, 'filtered' => 3], $page['pagination']);
    }

    public function testListGlobalSearchMatchesTheKey(): void
    {
        $page = $this->repository->list(1, 10, 'a_', []);

        self::assertCount(2, $page['data']);
        self::assertSame(3, $page['pagination']['total']);
        self::assertSame(2, $page['pagination']['filtered']);
    }

    public function testColumnFiltersAreRejectedExplicitly(): void
    {
        $this->expectException(LogicException::class);

        $this->repository->list(1, 10, null, ['value_type' => 'int']);
    }

    public function testKeysAreMatchedExactlyAndCaseSensitively(): void
    {
        $repository = new InMemorySettingQueryRepository(['maintenance' => '1']);

        self::assertNotNull($repository->findByKey('maintenance'));
        self::assertNull($repository->findByKey('Maintenance'));
    }

    public function testListRejectsPageAndPerPageBelowOne(): void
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
}

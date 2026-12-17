<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Docs;

use Maatify\Settings\Exception\SettingsExceptionInterface;
use Maatify\Settings\Repository\SettingQueryRepositoryInterface;
use Maatify\Settings\Testing\InMemorySettingQueryRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Pins the limits that the public source documentation states, to the behavior that proves them,
 * so a contract cannot silently claim more than the package guarantees.
 */
final class PublicContractDocumentationTest extends TestCase
{
    public function testTheExceptionMarkerDocumentsThatOtherThrowablesDoNotImplementIt(): void
    {
        $doc = (string) (new ReflectionClass(SettingsExceptionInterface::class))->getDocComment();

        foreach (['SettingsNotFoundException', 'SettingsInvalidArgumentException', 'SettingsStorageException', 'PaginationExecutionException', 'LogicException', 'PDOException'] as $mentioned) {
            self::assertStringContainsString($mentioned, $doc, 'The marker must name ' . $mentioned . ' to state its limits.');
        }
        self::assertStringNotContainsString('every exception', $doc);
    }

    public function testTheInMemoryRepositoryRejectionIsNotAPackageMarkerException(): void
    {
        $repository = new InMemorySettingQueryRepository(['a' => '1']);

        try {
            $repository->list(1, 10, null, ['value_type' => 'int']);
            self::fail('Column filters must be rejected.');
        } catch (\LogicException $e) {
            self::assertNotInstanceOf(SettingsExceptionInterface::class, $e);
        }
    }

    public function testTheListContractDocumentsThatFilterSupportIsRepositoryDependent(): void
    {
        $doc = (string) (new ReflectionMethod(SettingQueryRepositoryInterface::class, 'list'))->getDocComment();

        self::assertStringContainsString('repository-dependent', $doc);
        self::assertStringContainsString('LogicException', $doc, 'The contract must say that an implementation may reject filters it does not support.');
    }

    public function testTheListContractDocumentsThatBlankSearchHandlingIsRepositoryDependent(): void
    {
        $doc = (string) (new ReflectionMethod(SettingQueryRepositoryInterface::class, 'list'))->getDocComment();

        self::assertStringContainsString('whitespace-only', $doc, 'The contract must say how a whitespace-only search is handled per implementation.');
        self::assertStringContainsString('in-memory', $doc);
    }

    public function testTheListContractDocumentsWhichFieldsTheSearchCoversPerImplementation(): void
    {
        $doc = (string) (new ReflectionMethod(SettingQueryRepositoryInterface::class, 'list'))->getDocComment();

        self::assertStringContainsString('the key only', $doc, 'The contract must say that the in-memory test double searches the key only.');
        self::assertStringContainsString('administrator note', $doc);
    }

    public function testTheInMemorySearchCoversTheKeyOnly(): void
    {
        $repository = new InMemorySettingQueryRepository(['page_size' => '25', 'maintenance' => '0']);

        self::assertSame(['page_size'], array_map(static fn($item): string => $item->settingKey, $repository->list(1, 10, 'page', [])['data']));
        self::assertSame(0, $repository->list(1, 10, '25', [])['pagination']['filtered'], 'The stored value is not searched.');
    }

    public function testAWhitespaceOnlySearchIsASearchTermForTheInMemoryRepository(): void
    {
        $repository = new InMemorySettingQueryRepository(['maintenance' => '1', 'page_size' => '25']);

        self::assertSame(2, $repository->list(1, 10, '', [])['pagination']['filtered'], 'The empty string applies no search.');
        self::assertSame(2, $repository->list(1, 10, null, [])['pagination']['filtered'], 'Null applies no search.');
        self::assertSame(0, $repository->list(1, 10, '   ', [])['pagination']['filtered'], 'Whitespace is compared as text: no key contains it.');
    }
}

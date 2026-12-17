<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Management\Service;

use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Management\Service\DefaultSettingValueTypeProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Proves the validation rules the provider documents, including the lenient date handling. */
final class DefaultSettingValueTypeProviderTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function acceptedValues(): array
    {
        return [
            'bool zero' => ['0', 'bool'],
            'bool one' => ['1', 'bool'],
            'int positive' => ['15', 'int'],
            'int negative' => ['-3', 'int'],
            'int zero' => ['0', 'int'],
            'string anything' => ["any \u{1F30D} text", 'string'],
            'string empty' => ['', 'string'],
            'date iso' => ['2026-05-11', 'date'],
            'date relative expression is accepted (not enforced as YYYY-MM-DD)' => ['tomorrow', 'date'],
            'datetime iso' => ['2026-05-11 12:30:00', 'datetime'],
            'datetime date only is accepted' => ['2026-05-11', 'datetime'],
        ];
    }

    #[DataProvider('acceptedValues')]
    public function testAcceptsTheValuesItDocuments(string $value, string $type): void
    {
        $this->expectNotToPerformAssertions();

        (new DefaultSettingValueTypeProvider())->validate($value, $type);
    }

    /** @return array<string, array{string, string}> */
    public static function rejectedValues(): array
    {
        return [
            'bool word' => ['true', 'bool'],
            'bool two' => ['2', 'bool'],
            'bool empty' => ['', 'bool'],
            'int decimal' => ['1.5', 'int'],
            'int text' => ['abc', 'int'],
            'int trailing text' => ['12abc', 'int'],
            'int empty' => ['', 'int'],
            'date garbage' => ['not-a-date', 'date'],
            'datetime garbage' => ['32/13/2026 99:99', 'datetime'],
        ];
    }

    #[DataProvider('rejectedValues')]
    public function testRejectsValuesThatViolateTheTypeRules(string $value, string $type): void
    {
        $this->expectException(SettingsInvalidArgumentException::class);

        (new DefaultSettingValueTypeProvider())->validate($value, $type);
    }

    public function testAnUnknownTypeIsRejectedByEveryOperationThatNeedsAKnownType(): void
    {
        $provider = new DefaultSettingValueTypeProvider();

        self::assertFalse($provider->isValid('email'));
        self::assertFalse($provider->isValid('BOOL'), 'Matching is exact and case-sensitive.');

        try {
            $provider->label('email');
            self::fail('label() must reject an unknown type.');
        } catch (SettingsInvalidArgumentException $e) {
            self::assertStringContainsString('email', $e->getMessage());
        }

        $this->expectException(SettingsInvalidArgumentException::class);
        $provider->validate('x', 'email');
    }

    public function testListsAndLabelsTheBuiltInTypes(): void
    {
        $provider = new DefaultSettingValueTypeProvider();

        self::assertSame(['bool', 'int', 'string', 'date', 'datetime'], $provider->all());
        self::assertTrue($provider->isValid('datetime'));
        self::assertSame('Date (YYYY-MM-DD)', $provider->label('date'));
    }
}

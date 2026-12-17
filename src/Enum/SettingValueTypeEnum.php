<?php

declare(strict_types=1);

namespace Maatify\Settings\Enum;

/**
 * The value types the package understands out of the box.
 *
 * The backing string is what is stored in the `value_type` column and what the default type
 * provider validates against. Applications may use additional type identifiers by supplying
 * their own {@see \Maatify\Settings\Management\Service\SettingValueTypeProviderInterface};
 * those identifiers are not members of this enum.
 */
enum SettingValueTypeEnum: string
{
    case BOOL = 'bool';
    case INT = 'int';
    case STRING = 'string';
    case DATE = 'date';
    case DATETIME = 'datetime';

    /**
     * Returns the human-readable label shown to administrators, including the expected format for dates.
     */
    public function label(): string
    {
        return match ($this) {
            self::BOOL => 'Boolean',
            self::INT => 'Integer',
            self::STRING => 'String',
            self::DATE => 'Date (YYYY-MM-DD)',
            self::DATETIME => 'DateTime (YYYY-MM-DD HH:MM:SS)',
        };
    }

    /**
     * Resolves a stored type identifier to its case.
     *
     * @throws \ValueError when the identifier is not one of the built-in types; the message lists the allowed identifiers
     */
    public static function fromValue(string $value): self
    {
        return self::tryFrom($value) ?? throw new \ValueError(
            "Invalid setting value type: {$value}. Allowed: " . implode(', ', array_map(fn(self $e) => $e->value, self::cases())),
        );
    }

    /**
     * Returns every built-in type in declaration order.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }

    /**
     * Returns the identifiers of every built-in type in declaration order.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn(self $case) => $case->value, self::cases());
    }
}

<?php

declare(strict_types=1);

namespace Maatify\Settings\Management\Service;

use Maatify\Settings\Exception\SettingsInvalidArgumentException;
use Maatify\Settings\Management\Service\SettingValueTypeProviderInterface;
use Maatify\Settings\Enum\SettingValueTypeEnum;

/**
 * Type provider for the built-in {@see SettingValueTypeEnum} types.
 *
 * Validation rules: `bool` accepts exactly `'0'` or `'1'`; `int` accepts an optional minus sign
 * followed by digits only; `string` accepts anything; `date` and `datetime` accept any string
 * PHP's `DateTimeImmutable` can parse, which includes relative expressions such as `tomorrow`, so
 * the `YYYY-MM-DD` and `YYYY-MM-DD HH:MM:SS` formats shown in the labels are guidance rather than
 * an enforced format. Applications that need stricter or additional types supply their own
 * {@see SettingValueTypeProviderInterface}.
 */
final class DefaultSettingValueTypeProvider implements SettingValueTypeProviderInterface
{
    /**
     * Returns the identifiers of the built-in types in declaration order.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return SettingValueTypeEnum::values();
    }

    /**
     * Tells whether the identifier is one of the built-in types (exact, case-sensitive match).
     */
    public function isValid(string $type): bool
    {
        return SettingValueTypeEnum::tryFrom($type) !== null;
    }

    /**
     * Returns the administrator-facing label of a built-in type.
     *
     * @throws SettingsInvalidArgumentException when the identifier is not a built-in type
     */
    public function label(string $type): string
    {
        try {
            return SettingValueTypeEnum::fromValue($type)->label();
        } catch (\ValueError) {
            throw SettingsInvalidArgumentException::invalidValueType($type);
        }
    }

    /**
     * Checks a value against the rules of its type; returns normally when the value is acceptable.
     *
     * @throws SettingsInvalidArgumentException when the type is not a built-in type or the value violates the rules of its type
     */
    public function validate(string $value, string $type): void
    {
        try {
            $enumType = SettingValueTypeEnum::fromValue($type);
        } catch (\ValueError) {
            throw SettingsInvalidArgumentException::invalidValueType($type);
        }

        match ($enumType) {
            SettingValueTypeEnum::BOOL => $this->validateBool($value, $enumType),
            SettingValueTypeEnum::INT => $this->validateInt($value, $enumType),
            SettingValueTypeEnum::DATETIME => $this->validateDateTime($value, $enumType),
            SettingValueTypeEnum::DATE => $this->validateDate($value, $enumType),
            SettingValueTypeEnum::STRING => true,
        };
    }

    private function validateBool(string $value, SettingValueTypeEnum $type): void
    {
        if ($value !== '0' && $value !== '1') {
            throw SettingsInvalidArgumentException::invalidValueForType($value, $type->label());
        }
    }

    private function validateInt(string $value, SettingValueTypeEnum $type): void
    {
        if (! preg_match('/^-?\d+$/', $value)) {
            throw SettingsInvalidArgumentException::invalidValueForType($value, $type->label());
        }
    }

    /**
     * Accepts any string `DateTimeImmutable` can parse; the exact datetime format is not enforced.
     */
    private function validateDateTime(string $value, SettingValueTypeEnum $type): void
    {
        try {
            new \DateTimeImmutable($value);
        } catch (\Throwable) {
            throw SettingsInvalidArgumentException::invalidValueForType($value, $type->label());
        }
    }

    /**
     * Accepts any string `DateTimeImmutable` can parse; a date-only format is not enforced and a time part is not rejected.
     */
    private function validateDate(string $value, SettingValueTypeEnum $type): void
    {
        try {
            new \DateTimeImmutable($value);
        } catch (\Throwable) {
            throw SettingsInvalidArgumentException::invalidValueForType($value, $type->label());
        }
    }
}

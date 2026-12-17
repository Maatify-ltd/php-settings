<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;
use Maatify\Settings\Enum\SettingValueTypeEnum;

/**
 * Raised when a caller supplies an argument that violates the settings input contract.
 *
 * Extends the `maatify/exceptions` invalid-argument category, so it carries the HTTP 400 semantics
 * of that hierarchy. Construct it through the named factories.
 */
final class SettingsInvalidArgumentException extends InvalidArgumentMaatifyException implements SettingsExceptionInterface
{
    /**
     * A required field was empty or whitespace only.
     *
     * @param string $field name of the offending field, used in the message
     */
    public static function emptyField(string $field): self
    {
        return new self("Field [{$field}] must not be empty.");
    }

    /**
     * The setting exists but is flagged as not editable through the management service.
     */
    public static function keyNotEditable(string $key): self
    {
        return new self("Setting key [{$key}] is not editable from admin UI.");
    }

    /**
     * A type identifier is not one of the built-in types; the message lists the allowed identifiers.
     */
    public static function invalidValueType(string $valueType): self
    {
        $allowed = implode(', ', SettingValueTypeEnum::values());
        return new self("Invalid value type [{$valueType}]. Allowed: {$allowed}.");
    }

    /**
     * A value does not satisfy the rules of its declared type.
     *
     * @param string $typeLabel human-readable label of the type, as shown to administrators
     */
    public static function invalidValueForType(string $value, string $typeLabel): self
    {
        return new self("Invalid value [{$value}] for type [{$typeLabel}].");
    }

    /**
     * A pagination page number is below the one-based precondition.
     */
    public static function invalidPaginationPage(int $page): self
    {
        return new self("Pagination page must be at least 1, got [{$page}].");
    }

    /**
     * A pagination page size is below the positive precondition.
     */
    public static function invalidPaginationPerPage(int $perPage): self
    {
        return new self("Pagination per-page size must be at least 1, got [{$perPage}].");
    }
}

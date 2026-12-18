<?php

declare(strict_types=1);

namespace Maatify\Settings\Management\Service;

/**
 * Extension point that decides which setting value types exist and whether a value is acceptable
 * for a type.
 *
 * The management service calls {@see self::validate()} before every write. Implement it to add
 * application-specific types (for example an email address) or stricter rules; an implementation
 * that wants to keep the built-in types can delegate to {@see DefaultSettingValueTypeProvider}.
 */
interface SettingValueTypeProviderInterface
{
    /**
     * Returns the identifiers of every type this provider supports.
     *
     * @return list<string>
     */
    public function all(): array;

    /**
     * Tells whether the identifier is a type this provider supports.
     */
    public function isValid(string $type): bool;

    /**
     * Returns the administrator-facing label of a supported type.
     *
     * @throws \Maatify\Settings\Exception\SettingsInvalidArgumentException when the type is not supported
     */
    public function label(string $type): string;

    /**
     * Checks a value against the rules of its type and returns normally when it is acceptable.
     *
     * When invoked by {@see SettingManagementService::updateValue()} through a guarded command
     * repository (such as {@see \Maatify\Settings\Repository\Pdo\PdoSettingCommandRepository}),
     * this method runs inside an active locking transaction scope and must be pure: no I/O or SQL
     * on the connection, no reentrant repository calls, no transaction control, and no external
     * side effects.
     *
     * Any throwable raised by a custom provider propagates unchanged without wrapping, and whether
     * it implements {@see \Maatify\Settings\Exception\SettingsExceptionInterface} depends on its
     * actual class rather than its origin: throwing
     * {@see \Maatify\Settings\Exception\SettingsInvalidArgumentException} (recommended for
     * validation refusals) or another package exception implements that marker, whereas an
     * independent throwable (such as `\RuntimeException`) does not.
     *
     * @throws \Maatify\Settings\Exception\SettingsInvalidArgumentException when the type is not supported or the value violates its rules
     */
    public function validate(string $value, string $type): void;
}

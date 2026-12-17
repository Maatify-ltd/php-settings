<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

use Maatify\Exceptions\Exception\NotFound\ResourceNotFoundMaatifyException;

/**
 * Raised when a setting key does not exist.
 *
 * Extends the `maatify/exceptions` not-found category, so it carries the HTTP 404 semantics of that
 * hierarchy.
 */
final class SettingsNotFoundException extends ResourceNotFoundMaatifyException implements SettingsExceptionInterface
{
    /**
     * @param string $key the key that has no setting
     */
    public static function withKey(string $key): self
    {
        return new self("Setting with key [{$key}] not found.");
    }
}

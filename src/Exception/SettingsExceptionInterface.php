<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

/**
 * Marker implemented by the package's domain exceptions, {@see SettingsNotFoundException} and
 * {@see SettingsInvalidArgumentException}, so callers can catch those domain failures without
 * catching unrelated throwables.
 *
 * It is not implemented by every throwable that can leave the package: a `\PDOException` from the
 * database, a `\RuntimeException` from the PDO query repository when a statement fails on a
 * connection that does not throw, a `\ValueError` from {@see \Maatify\Settings\Enum\SettingValueTypeEnum::fromValue()}
 * and a `\LogicException` from the in-memory test double are raised as they are.
 */
interface SettingsExceptionInterface extends \Throwable {}

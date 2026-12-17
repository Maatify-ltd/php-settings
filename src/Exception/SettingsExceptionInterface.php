<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

/**
 * Marker implemented by the package's exceptions — {@see SettingsNotFoundException},
 * {@see SettingsInvalidArgumentException}, and {@see SettingsStorageException} — so callers can
 * catch settings-owned failures without catching unrelated throwables.
 *
 * It is not implemented by every throwable that can leave the package: a `\PDOException` from the
 * database driver, shared persistence exceptions such as
 * {@see \Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException}, a `\ValueError`
 * from {@see \Maatify\Settings\Enum\SettingValueTypeEnum::fromValue()} and a `\LogicException`
 * from the in-memory test double are raised as they are.
 */
interface SettingsExceptionInterface extends \Throwable {}

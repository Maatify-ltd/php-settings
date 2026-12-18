<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

/**
 * Marker implemented by the package's exceptions — {@see SettingsNotFoundException},
 * {@see SettingsInvalidArgumentException}, and {@see SettingsStorageException} — so callers can
 * catch settings-owned failures without catching unrelated throwables.
 *
 * It is not implemented by every throwable that can leave the package: a `\PDOException` from the
 * database driver, shared persistence exceptions implementing
 * {@see \Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface} (such as
 * {@see \Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException},
 * {@see \Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException},
 * {@see \Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException}, and
 * {@see \Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException}), a
 * `\ValueError` from {@see \Maatify\Settings\Enum\SettingValueTypeEnum::fromValue()} and a
 * `\LogicException` from the in-memory test double are raised as they are.
 */
interface SettingsExceptionInterface extends \Throwable {}

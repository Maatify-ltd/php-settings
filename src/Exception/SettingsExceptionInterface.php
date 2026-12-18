<?php

declare(strict_types=1);

namespace Maatify\Settings\Exception;

/**
 * Marker implemented by the package's exceptions — {@see SettingsNotFoundException},
 * {@see SettingsInvalidArgumentException}, and {@see SettingsStorageException} — so callers can
 * catch settings-owned failures without catching unrelated throwables.
 *
 * Whether a throwable implements this marker depends on its actual class rather than its origin:
 * a custom {@see \Maatify\Settings\Management\Service\SettingValueTypeProviderInterface} that
 * throws {@see SettingsInvalidArgumentException} still surfaces under this marker, whereas an
 * independent custom throwable (such as `\RuntimeException`) propagates unchanged without
 * wrapping and does not implement it. Likewise, a `\PDOException` from the database driver,
 * shared persistence exceptions implementing
 * {@see \Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface} (such as
 * {@see \Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException},
 * {@see \Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException},
 * {@see \Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException}, and
 * {@see \Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException}), a
 * `\ValueError` from {@see \Maatify\Settings\Enum\SettingValueTypeEnum::fromValue()} and a
 * `\LogicException` from the in-memory test double are raised as they are and do not implement
 * this marker.
 */
interface SettingsExceptionInterface extends \Throwable {}

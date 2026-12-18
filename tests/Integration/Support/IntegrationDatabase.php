<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Integration\Support;

use Maatify\Settings\Tests\Support\DisposableDatabaseGuard;
use PDO;
use RuntimeException;

/** Opens the Integration connection, but only to a database proven disposable. */
final class IntegrationDatabase
{
    /** @param array<int, mixed> $extraOptions */
    public static function connect(array $extraOptions = []): PDO
    {
        $dsn = self::requiredEnv('SETTINGS_INTEGRATION_DB_DSN');
        $user = self::requiredEnv('SETTINGS_INTEGRATION_DB_USER');

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            self::mysqlAttr('ATTR_MULTI_STATEMENTS') => false,
        ] + $extraOptions;

        $pdo = new PDO($dsn, $user, self::requiredEnv('SETTINGS_INTEGRATION_DB_PASSWORD'), $options);

        $databases = [];
        $statement = $pdo->query('SHOW DATABASES');
        if ($statement !== false) {
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $database) {
                if (is_string($database)) {
                    $databases[] = $database;
                }
            }
        }

        $token = getenv('SETTINGS_INTEGRATION_RUN_TOKEN');
        DisposableDatabaseGuard::assertDisposable($dsn, $user, $token === false ? null : $token, $databases);

        return $pdo;
    }

    private static function requiredEnv(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException(
                $name . ' is not set. Run the Integration suite through `composer test:integration`.',
            );
        }

        return $value;
    }

    public static function mysqlAttr(string $constantName): int
    {
        $value = constant('Pdo\\Mysql::' . $constantName);
        if (! is_int($value)) {
            throw new RuntimeException('Pdo\\Mysql::' . $constantName . ' is unavailable.');
        }

        return $value;
    }
}

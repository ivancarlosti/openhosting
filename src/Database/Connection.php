<?php

declare(strict_types=1);

namespace OpenHosting\Database;

use OpenHosting\Support\Env;
use PDO;
use RuntimeException;

/**
 * PDO factory that refuses anything but MariaDB 12.x, mirroring the installer
 * gate: MySQL, MariaDB 10/11 and unknown engines are hard errors.
 */
final class Connection
{
    public const SUPPORTED_ENGINE_PATTERN = '/^MARIADB_12\.\d+$/';

    public static function fromEnv(Env $env): PDO
    {
        return self::create(
            $env->get('DB_ENGINE', 'MARIADB_12.3') ?? 'MARIADB_12.3',
            $env->get('DB_HOST', '127.0.0.1') ?? '127.0.0.1',
            $env->get('DB_PORT', '3306') ?? '3306',
            $env->require('DB_DATABASE'),
            $env->require('DB_USERNAME'),
            $env->require('DB_PASSWORD'),
        );
    }

    public static function create(
        string $engine,
        string $host,
        string $port,
        string $database,
        string $username,
        string $password,
    ): PDO {
        self::assertEngine($engine);

        if (!preg_match('/^\d{1,5}$/', $port)) {
            throw new RuntimeException(sprintf('Invalid database port "%s".', $port));
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $host,
            $port,
            $database,
        );

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    }

    public static function assertEngine(string $engine): void
    {
        if (preg_match(self::SUPPORTED_ENGINE_PATTERN, $engine) === 1) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Database engine "%s" is not supported. OpenHosting requires MariaDB 12.x (DB_ENGINE=MARIADB_12.3); MySQL is never used.',
            $engine,
        ));
    }

    public static function series(string $engine): string
    {
        self::assertEngine($engine);

        return substr($engine, strlen('MARIADB_'));
    }

    public static function serverDescription(PDO $pdo): string
    {
        $statement = $pdo->query('SELECT VERSION()');
        $version = $statement === false ? false : $statement->fetchColumn();

        return is_string($version) ? $version : 'unknown';
    }
}

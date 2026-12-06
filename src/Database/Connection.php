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

    public const PANEL_ENGINE_MARIADB = 'mariadb';

    public const PANEL_ENGINE_SQLITE = 'sqlite';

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

    /**
     * The connection to the **panel's own** metadata (users, sites, sessions,
     * settings, events). This is deliberately separate from `fromEnv()`:
     *
     *  - `mariadb` keeps the historical layout and is the default when the key
     *    is absent, so an existing `.env` keeps working after an update;
     *  - `sqlite` stores the panel inventory in one file, like CloudPanel's
     *    `db.sq3`, so a MariaDB crash cannot take the panel login down. Hosted
     *    site databases stay on MariaDB in both modes.
     */
    public static function panel(Env $env): PDO
    {
        $engine = strtolower($env->get('PANEL_DB_ENGINE', self::PANEL_ENGINE_MARIADB) ?? self::PANEL_ENGINE_MARIADB);

        if ($engine === self::PANEL_ENGINE_SQLITE) {
            return self::sqlite($env->get('PANEL_DB_PATH', '/opt/openhosting/shared/panel.sqlite') ?? '/opt/openhosting/shared/panel.sqlite');
        }

        if ($engine !== self::PANEL_ENGINE_MARIADB) {
            throw new RuntimeException(sprintf(
                'PANEL_DB_ENGINE "%s" is not supported; use "sqlite" or "mariadb".',
                $engine,
            ));
        }

        return self::fromEnv($env);
    }

    public static function sqlite(string $path): PDO
    {
        if ($path !== ':memory:') {
            $directory = dirname($path);

            if (!is_dir($directory)) {
                throw new RuntimeException(sprintf('The panel SQLite directory "%s" does not exist.', $directory));
            }
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        if ($path !== ':memory:') {
            // WAL lets the panel write sessions while another request reads
            // sites; without it SQLite serialises every writer behind a lock.
            @$pdo->exec('PRAGMA journal_mode = WAL');
        }

        return $pdo;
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
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $statement = $pdo->query('SELECT sqlite_version()');
            $version = $statement === false ? false : $statement->fetchColumn();

            return 'SQLite ' . (is_string($version) ? $version : 'unknown');
        }

        $statement = $pdo->query('SELECT VERSION()');
        $version = $statement === false ? false : $statement->fetchColumn();

        return is_string($version) ? $version : 'unknown';
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Database;

use InvalidArgumentException;
use OpenHosting\Site\LinuxUser;
use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\Env;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Per-site MariaDB databases and their accounts.
 *
 * The panel database account only owns the `openhosting` schema, so creating a
 * site database uses the root credentials in
 * `/etc/openhosting/secrets/db-root.cnf`, exactly like the installer. The
 * password of a site database is encrypted with `APP_KEY` before it is written
 * to `database_users`; the plaintext is shown once by `db:add`.
 */
final class DatabaseManager
{
    private const HOSTS = ['localhost', '127.0.0.1'];

    private ?PDO $rootPdo = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CredentialCipher $cipher,
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly string $rootConfig = '/etc/openhosting/secrets/db-root.cnf',
        // Root authenticates through the local unix socket (unix_socket OR
        // mysql_native_password on root@localhost). TCP root@127.0.0.1 is not
        // created by the installer and would answer "Access denied".
        private readonly string $rootHost = 'localhost',
        private readonly int $rootPort = 3306,
        private readonly string $dumpBinary = '/usr/bin/mariadb-dump',
        private readonly LinuxUser $users = new LinuxUser(),
    ) {
    }

    /**
     * Best effort open, like SiteRepository: an unreachable panel database must
     * produce a clear command error, not a fatal type error.
     */
    public static function open(?string $envFile = null): ?self
    {
        try {
            $env = Env::locate($envFile);

            return new self(Connection::panel($env), CredentialCipher::fromEnv($env));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<DatabaseSummary>
     */
    public function all(?string $domain = null): array
    {
        $sql = 'SELECT sd.id, sd.name, s.domain, MIN(du.username) AS username, MIN(du.host) AS host, sd.created_at'
            . ' FROM site_databases sd'
            . ' LEFT JOIN sites s ON s.id = sd.site_id'
            . ' LEFT JOIN database_users du ON du.database_id = sd.id';

        $parameters = [];

        if ($domain !== null && $domain !== '') {
            $sql .= ' WHERE s.domain = :domain';
            $parameters['domain'] = DomainValidator::assertDomain($domain);
        }

        $sql .= ' GROUP BY sd.id, sd.name, s.domain, sd.created_at ORDER BY sd.name';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $rows = $statement->fetchAll();
        $databases = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $databases[] = self::summary($row);
            }
        }

        return $databases;
    }

    public function find(string $name): ?DatabaseSummary
    {
        $statement = $this->pdo->prepare(
            'SELECT sd.id, sd.name, s.domain, MIN(du.username) AS username, MIN(du.host) AS host, sd.created_at'
            . ' FROM site_databases sd'
            . ' LEFT JOIN sites s ON s.id = sd.site_id'
            . ' LEFT JOIN database_users du ON du.database_id = sd.id'
            . ' WHERE sd.name = :name GROUP BY sd.id, sd.name, s.domain, sd.created_at',
        );
        $statement->execute(['name' => DomainValidator::assertDatabaseName($name)]);
        $row = $statement->fetch();

        return is_array($row) ? self::summary($row) : null;
    }

    /**
     * @return list<array{id: int, username: string, host: string}>
     */
    public function users(string $name): array
    {
        $statement = $this->pdo->prepare(
            'SELECT du.id, du.username, du.host FROM database_users du'
            . ' JOIN site_databases sd ON sd.id = du.database_id WHERE sd.name = :name ORDER BY du.id',
        );
        $statement->execute(['name' => DomainValidator::assertDatabaseName($name)]);
        $users = [];

        foreach ($statement->fetchAll() as $row) {
            if (is_array($row)) {
                $users[] = [
                    'id' => (int) $row['id'],
                    'username' => (string) $row['username'],
                    'host' => (string) $row['host'],
                ];
            }
        }

        return $users;
    }

    public function create(
        string $domain,
        ?string $name = null,
        ?string $username = null,
        ?string $password = null,
    ): DatabaseCredentials {
        $domain = DomainValidator::assertDomain($domain);
        $siteId = $this->siteId($domain);

        if ($siteId === null) {
            throw new RuntimeException(sprintf(
                'No site "%s" is stored in the panel database; add the site before creating a database for it.',
                $domain,
            ));
        }

        $name = $name === null || trim($name) === ''
            ? self::defaultName($domain)
            : DomainValidator::assertDatabaseName(trim($name));
        $username = $username === null || trim($username) === ''
            ? $name
            : DomainValidator::assertDatabaseName(trim($username));
        $password = $password === null || $password === ''
            ? self::generatePassword()
            : self::assertPassword($password);

        if ($this->databaseRow('name', $name) !== null) {
            throw new RuntimeException(sprintf('Database "%s" is already managed by OpenHosting.', $name));
        }

        if ($this->schemaExists($name)) {
            throw new RuntimeException(sprintf(
                'Database "%s" already exists in MariaDB but is not managed by OpenHosting; drop it or choose another name.',
                $name,
            ));
        }

        if ($this->userExists($username)) {
            throw new RuntimeException(sprintf(
                'The MariaDB account "%s" already exists but is not managed by OpenHosting; choose another user name.',
                $username,
            ));
        }

        $siteUser = $this->siteUser($siteId);

        $this->createSchema($name);
        $this->createUser($username, $password, $name);

        try {
            $this->pdo->beginTransaction();
            $statement = $this->pdo->prepare('INSERT INTO site_databases (site_id, name) VALUES (:site_id, :name)');
            $statement->execute(['site_id' => $siteId, 'name' => $name]);
            $databaseId = (int) $this->pdo->lastInsertId();

            $insert = $this->pdo->prepare(
                'INSERT INTO database_users (database_id, username, password_encrypted, host)'
                . ' VALUES (:database_id, :username, :password, :host)',
            );
            $insert->execute([
                'database_id' => $databaseId,
                'username' => $username,
                'password' => $this->cipher->encrypt($password),
                'host' => self::HOSTS[0],
            ]);

            // `ohsite db:export/import` runs as the site user, so the plaintext
            // credentials live in a 0600 file under the site home, never in a
            // world-readable location.
            if ($siteUser !== null) {
                $this->users->writeDatabaseCredentials($siteUser, $name, $username, $password);
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($siteUser !== null) {
                $this->users->removeDatabaseCredentials($siteUser, $name);
            }

            $this->dropUser($username);
            $this->dropSchema($name);

            throw new RuntimeException(sprintf('Unable to record the database "%s": %s', $name, $exception->getMessage()), 0, $exception);
        }

        return new DatabaseCredentials($name, $username, $password, self::HOSTS);
    }

    /**
     * @return string the decrypted password of one database user
     */
    public function password(string $name, string $username): string
    {
        $statement = $this->pdo->prepare(
            'SELECT du.password_encrypted FROM database_users du'
            . ' JOIN site_databases sd ON sd.id = du.database_id'
            . ' WHERE sd.name = :name AND du.username = :username ORDER BY du.id LIMIT 1',
        );
        $statement->execute([
            'name' => DomainValidator::assertDatabaseName($name),
            'username' => DomainValidator::assertDatabaseName($username),
        ]);
        $value = $statement->fetchColumn();

        if (!is_string($value) || $value === '') {
            throw new RuntimeException(sprintf('No user "%s" belongs to the database "%s".', $username, $name));
        }

        return $this->cipher->decrypt($value);
    }

    /**
     * Drop a database and every account OpenHosting created for it.
     */
    public function delete(string $name, bool $drop = true): void
    {
        $name = DomainValidator::assertDatabaseName($name);
        $database = $this->find($name);

        if ($database === null) {
            throw new RuntimeException(sprintf('No OpenHosting database named "%s" exists.', $name));
        }

        $users = $this->users($name);
        $siteUser = $this->databaseSiteUser($name);

        if ($drop) {
            $this->dropSchema($name);
        }

        foreach ($users as $user) {
            $this->dropUser($user['username']);
        }

        $statement = $this->pdo->prepare('DELETE FROM site_databases WHERE name = :name');
        $statement->execute(['name' => $name]);

        if ($siteUser !== null) {
            $this->users->removeDatabaseCredentials($siteUser, $name);
        }
    }

    /**
     * Logical dump for backups; returns the SQL on stdout of mariadb-dump.
     */
    public function dump(string $name): string
    {
        $name = DomainValidator::assertDatabaseName($name);
        $result = $this->runner->run([
            $this->dumpBinary,
            '--defaults-file=' . $this->rootConfig,
            '--single-transaction',
            '--quick',
            '--routines',
            '--skip-comments',
            '--databases',
            $name,
        ]);

        if (!$result->successful()) {
            throw new RuntimeException(sprintf('Unable to dump the database "%s" (%s).', $name, $result->describe()));
        }

        return $result->output;
    }

    /**
     * @param array<string, string|int|bool|null> $context
     */
    public function recordEvent(string $type, string $message, array $context = []): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO events (type, severity, message, context) VALUES (:type, \'info\', :message, :context)',
        );
        $statement->execute([
            'type' => $type,
            'message' => $message,
            'context' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    private function schemaExists(string $name): bool
    {
        $statement = $this->rootPdo()->prepare(
            'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :name',
        );
        $statement->execute(['name' => $name]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function userExists(string $username): bool
    {
        $statement = $this->rootPdo()->prepare(
            'SELECT COUNT(*) FROM mysql.user WHERE User = :username',
        );
        $statement->execute(['username' => $username]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function createSchema(string $name): void
    {
        try {
            $this->rootPdo()->exec(sprintf(
                'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                $name,
            ));
        } catch (PDOException $exception) {
            throw new RuntimeException(sprintf('Unable to create the database "%s": %s', $name, $exception->getMessage()), 0, $exception);
        }
    }

    private function dropSchema(string $name): void
    {
        $this->rootPdo()->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $name));
    }

    private function createUser(string $username, string $password, string $database): void
    {
        foreach (self::HOSTS as $host) {
            try {
                $this->rootPdo()->exec(sprintf(
                    "CREATE USER IF NOT EXISTS '%s'@'%s' IDENTIFIED BY '%s'",
                    $username,
                    $host,
                    $password,
                ));
                $this->rootPdo()->exec(sprintf(
                    "ALTER USER '%s'@'%s' IDENTIFIED BY '%s'",
                    $username,
                    $host,
                    $password,
                ));
                $this->rootPdo()->exec(sprintf(
                    "GRANT ALL PRIVILEGES ON `%s`.* TO '%s'@'%s'",
                    $database,
                    $username,
                    $host,
                ));
            } catch (PDOException $exception) {
                throw new RuntimeException(sprintf('Unable to create the database user "%s": %s', $username, $exception->getMessage()), 0, $exception);
            }
        }
    }

    private function dropUser(string $username): void
    {
        foreach (self::HOSTS as $host) {
            try {
                $this->rootPdo()->exec(sprintf("DROP USER IF EXISTS '%s'@'%s'", $username, $host));
            } catch (PDOException) {
                // A missing account is not an error for a delete.
            }
        }
    }

    private function rootPdo(): PDO
    {
        if ($this->rootPdo instanceof PDO) {
            return $this->rootPdo;
        }

        if (!is_readable($this->rootConfig)) {
            throw new RuntimeException(sprintf(
                'The MariaDB root credentials are missing at "%s"; run "ohctl db:check" and re-run the installer.',
                $this->rootConfig,
            ));
        }

        $values = parse_ini_file($this->rootConfig, true);

        if (!is_array($values) || !isset($values['client']) || !is_array($values['client'])) {
            throw new RuntimeException(sprintf('Unable to parse the MariaDB credentials in "%s".', $this->rootConfig));
        }

        $client = $values['client'];
        $user = isset($client['user']) ? (string) $client['user'] : 'root';
        $password = isset($client['password']) ? (string) $client['password'] : '';

        $this->rootPdo = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $this->rootHost, $this->rootPort),
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );

        return $this->rootPdo;
    }

    private function siteId(string $domain): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM sites WHERE domain = :domain');
        $statement->execute(['domain' => $domain]);
        $id = $statement->fetchColumn();

        return is_numeric($id) ? (int) $id : null;
    }

    private function siteUser(int $siteId): ?string
    {
        $statement = $this->pdo->prepare('SELECT site_user FROM sites WHERE id = :id');
        $statement->execute(['id' => $siteId]);
        $user = $statement->fetchColumn();

        return is_string($user) && $user !== '' ? $user : null;
    }

    private function databaseSiteUser(string $database): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT s.site_user FROM site_databases sd JOIN sites s ON s.id = sd.site_id WHERE sd.name = :name',
        );
        $statement->execute(['name' => $database]);
        $user = $statement->fetchColumn();

        return is_string($user) && $user !== '' ? $user : null;
    }

    private function databaseRow(string $column, string $value): ?int
    {
        if (!in_array($column, ['name', 'id'], true)) {
            throw new InvalidArgumentException('Unsupported database lookup column.');
        }

        $statement = $this->pdo->prepare(sprintf('SELECT id FROM site_databases WHERE %s = :value', $column));
        $statement->execute(['value' => $value]);
        $id = $statement->fetchColumn();

        return is_numeric($id) ? (int) $id : null;
    }

    public static function defaultName(string $domain): string
    {
        $candidate = preg_replace('/[^a-z0-9]+/i', '_', DomainValidator::assertDomain($domain)) ?? '';
        $candidate = trim($candidate, '_');
        $candidate = substr($candidate, 0, 48);
        $candidate = rtrim($candidate, '_');

        if ($candidate === '') {
            $candidate = 'site';
        }

        return DomainValidator::assertDatabaseName($candidate . '_db');
    }

    public static function generatePassword(int $length = 28): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $maximum = strlen($alphabet) - 1;
        $password = '';

        for ($index = 0; $index < $length; $index++) {
            $password .= $alphabet[random_int(0, $maximum)];
        }

        return $password;
    }

    public static function assertPassword(string $password): string
    {
        if (strlen($password) < 12 || strlen($password) > 128) {
            throw new InvalidArgumentException('The database password must be 12-128 characters long.');
        }

        if (preg_match('/^[A-Za-z0-9._@%+=-]+$/', $password) !== 1) {
            throw new InvalidArgumentException('The database password may only contain letters, digits and . _ @ % + = -.');
        }

        return $password;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function summary(array $row): DatabaseSummary
    {
        $username = $row['username'] ?? null;
        $host = $row['host'] ?? null;
        $createdAt = $row['created_at'] ?? null;

        return new DatabaseSummary(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            siteDomain: is_string($row['domain'] ?? null) ? $row['domain'] : null,
            username: is_string($username) ? $username : null,
            host: is_string($host) ? $host : null,
            createdAt: is_string($createdAt) ? $createdAt : null,
        );
    }
}

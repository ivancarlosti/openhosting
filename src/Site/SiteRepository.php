<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Database\Connection;
use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\Env;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * The `sites` row of a site, so the panel UI reads exactly what the CLI wrote.
 *
 * Best effort like `PanelConfig`: an unreachable panel database must not stop an
 * administrator from provisioning a site, so `open()` returns null and the
 * command warns instead. The port is the exception - it lives in the database
 * *and* in the pool file, so an un-migrated schema is reported loudly.
 *
 * Reads go through `SiteCatalog`, the interface the panel depends on; only the
 * CLI writes rows, because a row has to describe what was actually provisioned.
 */
final class SiteRepository implements SiteCatalog
{
    public const STATUSES = [
        SiteSummary::STATUS_ACTIVE,
        SiteSummary::STATUS_SUSPENDED,
        SiteSummary::STATUS_MAINTENANCE,
    ];

    private const COLUMNS = 'domain, site_user, site_type, php_version, root_directory,'
        . ' php_fpm_port, app_port, app_command, reverse_proxy_url, http3_enabled, status, created_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function open(?string $envFile = null): ?self
    {
        try {
            return new self(Connection::panel(Env::locate($envFile)));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<int>
     */
    public function usedPorts(): array
    {
        return $this->usedPortColumn('php_fpm_port');
    }

    /**
     * @return list<int>
     */
    public function usedAppPorts(): array
    {
        return $this->usedPortColumn('app_port');
    }

    /**
     * @return list<int>
     */
    private function usedPortColumn(string $column): array
    {
        if (!in_array($column, ['php_fpm_port', 'app_port'], true)) {
            throw new RuntimeException('Unsupported port column.');
        }

        $statement = $this->pdo->query('SELECT ' . $column . ' FROM sites WHERE ' . $column . ' IS NOT NULL');
        $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
        $ports = [];

        foreach ($rows as $port) {
            if (is_numeric($port)) {
                $ports[] = (int) $port;
            }
        }

        return $ports;
    }

    /**
     * @return list<SiteSummary>
     */
    public function all(): array
    {
        $statement = $this->pdo->query('SELECT ' . self::COLUMNS . ' FROM sites ORDER BY domain');
        $rows = $statement === false ? [] : $statement->fetchAll();
        $sites = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $sites[] = self::summary($row);
            }
        }

        return $sites;
    }

    public function find(string $domain): ?SiteSummary
    {
        $statement = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM sites WHERE domain = :domain');
        $statement->execute(['domain' => DomainValidator::assertDomain($domain)]);
        $row = $statement->fetch();

        return is_array($row) ? self::summary($row) : null;
    }

    /**
     * @return list<SiteSummary>
     */
    public function allForUser(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT s.' . str_replace(', ', ', s.', self::COLUMNS)
            . ' FROM sites s JOIN user_sites us ON us.site_id = s.id'
            . ' WHERE us.user_id = :user_id ORDER BY s.domain',
        );
        $statement->execute(['user_id' => $userId]);
        $sites = [];

        foreach ($statement->fetchAll() as $row) {
            if (is_array($row)) {
                $sites[] = self::summary($row);
            }
        }

        return $sites;
    }

    public function canManage(int $userId, string $domain): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM sites s JOIN user_sites us ON us.site_id = s.id'
            . ' WHERE us.user_id = :user_id AND s.domain = :domain',
        );
        $statement->execute([
            'user_id' => $userId,
            'domain' => DomainValidator::assertDomain($domain),
        ]);

        return $statement->fetchColumn() !== false;
    }

    public function assignUser(int $userId, string $domain): void
    {
        $domain = DomainValidator::assertDomain($domain);
        $siteId = $this->idOf($domain);

        if ($siteId === null) {
            throw new RuntimeException(sprintf('No site "%s" exists.', $domain));
        }

        if (!$this->userExists($userId)) {
            throw new RuntimeException(sprintf('No panel account with id %d exists.', $userId));
        }

        if ($this->canManage($userId, $domain)) {
            return;
        }

        $statement = $this->pdo->prepare('INSERT INTO user_sites (user_id, site_id) VALUES (:user_id, :site_id)');
        $statement->execute(['user_id' => $userId, 'site_id' => $siteId]);
    }

    public function unassignUser(int $userId, string $domain): void
    {
        $siteId = $this->idOf(DomainValidator::assertDomain($domain));

        if ($siteId === null) {
            return;
        }

        $statement = $this->pdo->prepare('DELETE FROM user_sites WHERE user_id = :user_id AND site_id = :site_id');
        $statement->execute(['user_id' => $userId, 'site_id' => $siteId]);
    }

    private function userExists(int $userId): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);

        return $statement->fetchColumn() !== false;
    }

    public function countForSiteUser(string $siteUser): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM sites WHERE site_user = :site_user');
        $statement->execute(['site_user' => DomainValidator::assertSiteUser($siteUser)]);
        $count = $statement->fetchColumn();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function setStatus(string $domain, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new RuntimeException(sprintf('Unknown site status "%s".', $status));
        }

        $statement = $this->pdo->prepare('UPDATE sites SET status = :status WHERE domain = :domain');
        $statement->execute([
            'status' => $status,
            'domain' => DomainValidator::assertDomain($domain),
        ]);
    }

    public function delete(string $domain): void
    {
        $statement = $this->pdo->prepare('DELETE FROM sites WHERE domain = :domain');
        $statement->execute(['domain' => DomainValidator::assertDomain($domain)]);
    }

    public function save(
        string $domain,
        string $siteUser,
        string $phpVersion,
        int $phpFpmPort,
        string $rootDirectory,
        bool $http3,
    ): void {
        $this->saveSite(
            $domain,
            $siteUser,
            'php',
            $phpVersion,
            $phpFpmPort,
            $rootDirectory,
            $http3,
        );
    }

    /**
     * Write the row for any site type. The PHP-specific `save()` above stays as
     * a convenience for the commands that only deal with PHP sites.
     */
    public function saveSite(
        string $domain,
        string $siteUser,
        string $siteType,
        ?string $phpVersion,
        ?int $phpFpmPort,
        string $rootDirectory,
        bool $http3,
        ?int $appPort = null,
        ?string $appCommand = null,
        ?string $reverseProxyUrl = null,
    ): void {
        if (!in_array($siteType, SiteType::ALL, true)) {
            throw new RuntimeException(sprintf('Unknown site type "%s".', $siteType));
        }

        $values = [
            'domain' => DomainValidator::assertDomain($domain),
            'site_user' => DomainValidator::assertSiteUser($siteUser),
            'site_type' => $siteType,
            'php_version' => $phpVersion === null ? null : DomainValidator::assertPhpVersion($phpVersion),
            'root_directory' => DomainValidator::assertRootDirectory($rootDirectory),
            'php_fpm_port' => $phpFpmPort,
            'app_port' => $appPort,
            'app_command' => $appCommand,
            'reverse_proxy_url' => $reverseProxyUrl,
            'http3' => $http3 ? 1 : 0,
        ];

        try {
            $id = $this->idOf($domain);

            if ($id === null) {
                $statement = $this->pdo->prepare(
                    'INSERT INTO sites (domain, site_user, site_type, php_version, root_directory, php_fpm_port,'
                    . ' app_port, app_command, reverse_proxy_url, http3_enabled, status)'
                    . ' VALUES (:domain, :site_user, :site_type, :php_version, :root_directory, :php_fpm_port,'
                    . ' :app_port, :app_command, :reverse_proxy_url, :http3, \'active\')',
                );
                $statement->execute($values);

                return;
            }

            // Update by id, never with ON DUPLICATE KEY UPDATE: a port owned by
            // another site is a duplicate key too, and the upsert form would
            // "resolve" it by silently rewriting that other site's row.
            $statement = $this->pdo->prepare(
                'UPDATE sites SET site_user = :site_user, site_type = :site_type, php_version = :php_version,'
                . ' root_directory = :root_directory, php_fpm_port = :php_fpm_port, app_port = :app_port,'
                . ' app_command = :app_command, reverse_proxy_url = :reverse_proxy_url, http3_enabled = :http3'
                . ' WHERE id = :id',
            );
            $statement->execute([
                'site_user' => $values['site_user'],
                'site_type' => $values['site_type'],
                'php_version' => $values['php_version'],
                'root_directory' => $values['root_directory'],
                'php_fpm_port' => $values['php_fpm_port'],
                'app_port' => $values['app_port'],
                'app_command' => $values['app_command'],
                'reverse_proxy_url' => $values['reverse_proxy_url'],
                'http3' => $values['http3'],
                'id' => $id,
            ]);
        } catch (PDOException $exception) {
            // 1062: duplicate port. 1054: a column is missing (un-migrated schema).
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new RuntimeException(sprintf(
                    'Port %s already belongs to another site; pick a free port.',
                    $phpFpmPort ?? $appPort ?? '(unknown)',
                ), 0, $exception);
            }

            if (($exception->errorInfo[1] ?? null) === 1054) {
                throw new RuntimeException(
                    'The sites table is missing a column this release needs; run "ohctl db:migrate --force" and retry.',
                    0,
                    $exception,
                );
            }

            throw $exception;
        }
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

    private function idOf(string $domain): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM sites WHERE domain = :domain');
        $statement->execute(['domain' => DomainValidator::assertDomain($domain)]);
        $id = $statement->fetchColumn();

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function summary(array $row): SiteSummary
    {
        $port = $row['php_fpm_port'] ?? null;
        $createdAt = $row['created_at'] ?? null;

        $appPort = $row['app_port'] ?? null;
        $appCommand = $row['app_command'] ?? null;
        $reverseProxyUrl = $row['reverse_proxy_url'] ?? null;
        $phpVersion = $row['php_version'] ?? null;

        return new SiteSummary(
            domain: self::text($row['domain'] ?? null),
            siteUser: self::text($row['site_user'] ?? null),
            siteType: self::text($row['site_type'] ?? null, 'php'),
            phpVersion: is_string($phpVersion) && $phpVersion !== '' ? $phpVersion : null,
            rootDirectory: self::text($row['root_directory'] ?? null, DomainValidator::DEFAULT_ROOT_DIRECTORY),
            phpFpmPort: is_numeric($port) ? (int) $port : null,
            // MariaDB returns `TINYINT(1)` as a string, where "0" is truthy.
            http3: (int) ($row['http3_enabled'] ?? 1) === 1,
            status: self::text($row['status'] ?? null, SiteSummary::STATUS_ACTIVE),
            createdAt: is_string($createdAt) && $createdAt !== '' ? $createdAt : null,
            appPort: is_numeric($appPort) ? (int) $appPort : null,
            appCommand: is_string($appCommand) && $appCommand !== '' ? $appCommand : null,
            reverseProxyUrl: is_string($reverseProxyUrl) && $reverseProxyUrl !== '' ? $reverseProxyUrl : null,
        );
    }

    private static function text(mixed $value, string $default = ''): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
    }
}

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
 */
final class SiteRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function open(?string $envFile = null): ?self
    {
        try {
            return new self(Connection::fromEnv(Env::locate($envFile)));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<int>
     */
    public function usedPorts(): array
    {
        $statement = $this->pdo->query('SELECT php_fpm_port FROM sites WHERE php_fpm_port IS NOT NULL');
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
     * @return array{id: int, site_user: string, php_fpm_port: int|null}|null
     */
    public function find(string $domain): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, site_user, php_fpm_port FROM sites WHERE domain = :domain');
        $statement->execute(['domain' => DomainValidator::assertDomain($domain)]);
        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'site_user' => (string) $row['site_user'],
            'php_fpm_port' => $row['php_fpm_port'] === null ? null : (int) $row['php_fpm_port'],
        ];
    }

    public function save(
        string $domain,
        string $siteUser,
        string $phpVersion,
        int $phpFpmPort,
        string $rootDirectory,
        bool $http3,
    ): void {
        $values = [
            'domain' => DomainValidator::assertDomain($domain),
            'site_user' => DomainValidator::assertSiteUser($siteUser),
            'php_version' => DomainValidator::assertPhpVersion($phpVersion),
            'root_directory' => DomainValidator::assertRootDirectory($rootDirectory),
            'php_fpm_port' => $phpFpmPort,
            'http3' => $http3 ? 1 : 0,
        ];

        try {
            $existing = $this->find($domain);

            if ($existing === null) {
                $statement = $this->pdo->prepare(
                    'INSERT INTO sites (domain, site_user, site_type, php_version, root_directory, php_fpm_port, http3_enabled, status)'
                    . ' VALUES (:domain, :site_user, \'php\', :php_version, :root_directory, :php_fpm_port, :http3, \'active\')',
                );
                $statement->execute($values);

                return;
            }

            // Update by id, never with ON DUPLICATE KEY UPDATE: a port owned by
            // another site is a duplicate key too, and the upsert form would
            // "resolve" it by silently rewriting that other site's row.
            $statement = $this->pdo->prepare(
                'UPDATE sites SET site_user = :site_user, site_type = \'php\', php_version = :php_version,'
                . ' root_directory = :root_directory, php_fpm_port = :php_fpm_port, http3_enabled = :http3'
                . ' WHERE id = :id',
            );
            $statement->execute([
                'site_user' => $values['site_user'],
                'php_version' => $values['php_version'],
                'root_directory' => $values['root_directory'],
                'php_fpm_port' => $values['php_fpm_port'],
                'http3' => $values['http3'],
                'id' => $existing['id'],
            ]);
        } catch (PDOException $exception) {
            // 1062: duplicate port. 1054: php_fpm_port does not exist yet.
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw new RuntimeException(sprintf(
                    'Port %d already belongs to another site; pick a free port with --php-fpm-port.',
                    $phpFpmPort,
                ), 0, $exception);
            }

            if (($exception->errorInfo[1] ?? null) === 1054) {
                throw new RuntimeException(
                    'The sites table has no php_fpm_port column yet; run "ohctl db:migrate --force" and retry.',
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
}

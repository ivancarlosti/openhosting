<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use OpenHosting\Database\Connection;
use OpenHosting\Support\Env;
use PDO;
use Throwable;

/**
 * What the panel can say about itself without trusting anything else: the
 * release version, the PHP build it runs on, the host it answers for and the
 * two things that actually break panels (a missing `.env`, an unreachable
 * database).
 *
 * Every field is best effort - a broken configuration is the reason someone
 * opens the panel, so it must still render.
 */
final class PanelStatus
{
    public const DATABASE_OK = 'ok';

    public const DATABASE_UNAVAILABLE = 'unavailable';

    public function __construct(
        public readonly string $version,
        public readonly string $phpVersion,
        public readonly string $hostname,
        public readonly bool $configured,
        public readonly string $database,
        public readonly ?string $panelDomain = null,
        public readonly string $panelPort = '8443',
        public readonly string $environment = 'production',
    ) {
    }

    public static function detect(string $version, ?string $envFile = null): self
    {
        try {
            $env = Env::locate($envFile);
        } catch (Throwable) {
            return new self($version, PHP_VERSION, self::hostname(), false, self::DATABASE_UNAVAILABLE);
        }

        $pdo = null;

        try {
            $pdo = Connection::fromEnv($env);
            $pdo->query('SELECT 1');
        } catch (Throwable) {
            $pdo = null;
        }

        return self::fromEnv($env, $pdo, $version);
    }

    /**
     * @param PDO|null $pdo an already-tested connection, or null when the panel
     *                      cannot reach its database
     */
    public static function fromEnv(?Env $env, ?PDO $pdo, string $version): self
    {
        $domain = null;

        if ($pdo !== null) {
            try {
                $domain = (new PanelConfig($pdo))->domain();
            } catch (Throwable) {
                $domain = null;
            }
        }

        return new self(
            version: $version,
            phpVersion: PHP_VERSION,
            hostname: self::hostname(),
            configured: $env !== null,
            database: $pdo === null ? self::DATABASE_UNAVAILABLE : self::DATABASE_OK,
            panelDomain: $domain,
            panelPort: $env?->get('OPENHOSTING_PANEL_PORT', '8443') ?? '8443',
            environment: $env?->get('APP_ENV', 'production') ?? 'production',
        );
    }

    public function databaseIsUp(): bool
    {
        return $this->database === self::DATABASE_OK;
    }

    public function address(): string
    {
        return $this->panelDomain ?? ('port ' . $this->panelPort);
    }

    /**
     * @return array<string, string|bool|null>
     */
    public function toContext(): array
    {
        return [
            'version' => $this->version,
            'php_version' => $this->phpVersion,
            'hostname' => $this->hostname,
            'configured' => $this->configured,
            'database' => $this->database,
            'panel_domain' => $this->panelDomain,
            'panel_port' => $this->panelPort,
            'environment' => $this->environment,
        ];
    }

    private static function hostname(): string
    {
        $hostname = gethostname();

        return is_string($hostname) && $hostname !== '' ? $hostname : php_uname('n');
    }
}

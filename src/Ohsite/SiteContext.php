<?php

declare(strict_types=1);

namespace OpenHosting\Ohsite;

use OpenHosting\Support\DomainValidator;
use RuntimeException;

/**
 * The site-user side of the panel: who is running `ohsite`, where the metadata
 * files are, and which of them this account may read.
 *
 * Nothing here talks to the panel database. The metadata and database `.cnf`
 * files are written by `ohctl` under `/home/<site-user>/.openhosting`, owned by
 * that user, so a compromised site can only reach its own sites.
 */
final class SiteContext
{
    public function __construct(
        public readonly string $user,
        public readonly string $home,
    ) {
    }

    public static function current(): self
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            throw new RuntimeException('The POSIX extension is required by ohtsite.');
        }

        $uid = posix_geteuid();

        if ($uid < 1000) {
            throw new RuntimeException('ohsite must run as a site user, not root.');
        }

        $account = posix_getpwuid($uid);

        if (!is_array($account)) {
            throw new RuntimeException('Unable to determine the current account.');
        }

        $user = (string) $account['name'];
        $home = rtrim((string) $account['dir'], '/');

        if (preg_match('/^[a-z][a-z0-9-]*[a-z0-9]$/', $user) !== 1 || $home !== '/home/' . $user) {
            throw new RuntimeException(sprintf('Refusing to run for "%s": expected a site account under /home.', $user));
        }

        return new self($user, $home);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sites(): array
    {
        $directory = $this->home . '/.openhosting/sites';

        if (!is_dir($directory)) {
            return [];
        }

        $sites = [];

        foreach (glob($directory . '/*.json') ?: [] as $file) {
            $decoded = json_decode((string) file_get_contents($file), true);

            if (is_array($decoded) && ($decoded['site_user'] ?? null) === $this->user) {
                $sites[] = $decoded;
            }
        }

        usort($sites, static fn (array $a, array $b): int => strcmp((string) ($a['domain'] ?? ''), (string) ($b['domain'] ?? '')));

        return $sites;
    }

    /**
     * @return array<string, mixed>
     */
    public function site(string $domain): array
    {
        $domain = DomainValidator::assertDomain($domain);
        $file = $this->home . '/.openhosting/sites/' . $domain . '.json';

        if (!is_file($file)) {
            throw new RuntimeException(sprintf('Site "%s" does not belong to %s.', $domain, $this->user));
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        if (!is_array($decoded) || ($decoded['site_user'] ?? null) !== $this->user) {
            throw new RuntimeException(sprintf('Site "%s" does not belong to %s.', $domain, $this->user));
        }

        return $decoded;
    }

    /**
     * @return list<string>
     */
    public function databases(): array
    {
        $directory = $this->home . '/.openhosting/databases';

        if (!is_dir($directory)) {
            return [];
        }

        $names = [];

        foreach (glob($directory . '/*.cnf') ?: [] as $file) {
            $names[] = basename($file, '.cnf');
        }

        sort($names);

        return $names;
    }

    public function credentialsPath(string $database): string
    {
        $database = DomainValidator::assertDatabaseName($database);
        $path = $this->home . '/.openhosting/databases/' . $database . '.cnf';

        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Database "%s" does not belong to %s.', $database, $this->user));
        }

        return $path;
    }

    public function logPath(string $domain, string $type): string
    {
        $domain = DomainValidator::assertDomain($domain);
        $this->site($domain);

        if (!in_array($type, ['access', 'error'], true)) {
            throw new RuntimeException('Log type must be "access" or "error".');
        }

        return $this->home . '/logs/' . $domain . '.' . $type . '.log';
    }
}

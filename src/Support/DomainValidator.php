<?php

declare(strict_types=1);

namespace OpenHosting\Support;

/**
 * Domain, site-user, database and PHP version validation.
 *
 * Every value that reaches a shell argument, a filesystem path or a SQL
 * identifier must pass through this class first.
 */
final class DomainValidator
{
    public const DEFAULT_PHP = '8.6';

    /** Minimum length of a site-user password (`chpasswd` receives it). */
    public const MIN_PASSWORD_LENGTH = 12;

    /** Public directory that nginx serves; one path segment below the domain. */
    public const DEFAULT_ROOT_DIRECTORY = 'public';

    /** @var list<string> */
    public const PHP_VERSIONS = ['8.2', '8.3', '8.4', '8.5', '8.6'];

    /** @var list<string> */
    public const RESERVED_USERS = [
        'root', 'admin', 'www-data', 'mysql', 'openhosting', 'systemd', 'valkey',
        'nginx', 'ftp', 'postfix', 'nobody', 'daemon', 'bin', 'sys', 'sync',
    ];

    public static function isValidDomain(string $domain): bool
    {
        if ($domain === '' || strlen($domain) > 253) {
            return false;
        }

        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }

        if (str_contains($domain, '_') || str_contains($domain, ' ')) {
            return false;
        }

        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return false;
        }

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                return false;
            }

            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                return false;
            }
        }

        // Reject bare IPv4 addresses: vhosts must be hostname based.
        if (filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        return true;
    }

    public static function assertDomain(string $domain): string
    {
        $normalised = strtolower(trim($domain));

        if (!self::isValidDomain($normalised)) {
            throw new \InvalidArgumentException(sprintf('Invalid domain name: "%s".', $domain));
        }

        return $normalised;
    }

    public static function isValidSiteUser(string $user): bool
    {
        if (strlen($user) < 3 || strlen($user) > 32) {
            return false;
        }

        if (!preg_match('/^[a-z][a-z0-9-]*[a-z0-9]$/', $user)) {
            return false;
        }

        return !in_array($user, self::RESERVED_USERS, true);
    }

    public static function assertSiteUser(string $user): string
    {
        if (!self::isValidSiteUser($user)) {
            throw new \InvalidArgumentException(sprintf('Invalid site user: "%s".', $user));
        }

        return $user;
    }

    public static function siteUserFromDomain(string $domain): string
    {
        $domain = self::assertDomain($domain);
        $candidate = preg_replace('/[^a-z0-9]+/', '-', $domain) ?? $domain;
        $candidate = trim($candidate, '-');
        $candidate = substr($candidate, 0, 32);
        $candidate = rtrim($candidate, '-');

        if (!self::isValidSiteUser($candidate)) {
            throw new \InvalidArgumentException(
                sprintf('Domain "%s" cannot be converted into a valid site user name; pass one explicitly.', $domain),
            );
        }

        return $candidate;
    }

    /**
     * Password for a new site user. It travels to `chpasswd` on stdin, so a
     * colon or a newline would corrupt the record and is rejected here.
     */
    public static function assertSiteUserPassword(string $password, ?string $siteUser = null): string
    {
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'The site-user password must be at least %d characters long.',
                self::MIN_PASSWORD_LENGTH,
            ));
        }

        if (strlen($password) > 128) {
            throw new \InvalidArgumentException('The site-user password must not be longer than 128 characters.');
        }

        if (preg_match('/[\x00-\x1f\x7f:]/', $password) === 1) {
            throw new \InvalidArgumentException('The site-user password must not contain control characters or a colon.');
        }

        if (preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/[^A-Za-z]/', $password) !== 1) {
            throw new \InvalidArgumentException('The site-user password must mix letters with digits or symbols.');
        }

        if ($siteUser !== null && $siteUser !== '' && stripos($password, $siteUser) !== false) {
            throw new \InvalidArgumentException('The site-user password must not contain the site user name.');
        }

        return $password;
    }

    /**
     * Public directory inside the site root. Exactly one path segment, so the
     * document root can never be pointed outside `/home/<site-user>/htdocs`.
     */
    public static function isValidRootDirectory(string $directory): bool
    {
        if ($directory === '.' || $directory === '..') {
            return false;
        }

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', $directory) === 1;
    }

    public static function assertRootDirectory(string $directory): string
    {
        $normalised = trim(trim($directory), '/');

        if (!self::isValidRootDirectory($normalised)) {
            throw new \InvalidArgumentException(sprintf('Invalid root directory: "%s".', $directory));
        }

        return $normalised;
    }

    public static function isValidDatabaseName(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_]{1,64}$/', $name);
    }

    public static function assertDatabaseName(string $name): string
    {
        if (!self::isValidDatabaseName($name)) {
            throw new \InvalidArgumentException(sprintf('Invalid database name: "%s".', $name));
        }

        return $name;
    }

    public static function isValidPhpVersion(string $version): bool
    {
        return in_array($version, self::PHP_VERSIONS, true);
    }

    public static function assertPhpVersion(string $version): string
    {
        if (!self::isValidPhpVersion($version)) {
            throw new \InvalidArgumentException(
                sprintf('Unsupported PHP version "%s"; OpenHosting supports %s.', $version, implode(', ', self::PHP_VERSIONS)),
            );
        }

        return $version;
    }
}

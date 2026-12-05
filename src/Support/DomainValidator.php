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

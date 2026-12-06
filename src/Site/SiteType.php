<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use InvalidArgumentException;

/**
 * The site types OpenHosting can provision.
 *
 * The database stores the same strings (`sites.site_type` enum). Keeping the
 * list in one place is what lets the CLI, the panel wizard and the migration
 * agree on what "supported" means.
 */
final class SiteType
{
    public const PHP = 'php';

    public const WORDPRESS = 'wordpress';

    public const STATIC = 'static';

    public const NODEJS = 'nodejs';

    public const PYTHON = 'python';

    public const REVERSE_PROXY = 'reverse-proxy';

    /** @var list<string> */
    public const ALL = [
        self::PHP,
        self::WORDPRESS,
        self::STATIC,
        self::NODEJS,
        self::PYTHON,
        self::REVERSE_PROXY,
    ];

    /** @var list<string> */
    public const PHP_TYPES = [self::PHP, self::WORDPRESS];

    /** @var list<string> */
    public const APPLICATION_TYPES = [self::NODEJS, self::PYTHON];

    public static function assert(string $type): string
    {
        $normalised = strtolower(trim($type));

        if (!in_array($normalised, self::ALL, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown site type "%s"; choose one of: %s.',
                $type,
                implode(', ', self::ALL),
            ));
        }

        return $normalised;
    }

    public static function isPhp(string $type): bool
    {
        return in_array($type, self::PHP_TYPES, true);
    }

    public static function isApplication(string $type): bool
    {
        return in_array($type, self::APPLICATION_TYPES, true);
    }

    public static function label(string $type): string
    {
        return match ($type) {
            self::PHP => 'PHP',
            self::WORDPRESS => 'WordPress',
            self::STATIC => 'Static',
            self::NODEJS => 'Node.js',
            self::PYTHON => 'Python',
            self::REVERSE_PROXY => 'Reverse proxy',
            default => $type,
        };
    }
}

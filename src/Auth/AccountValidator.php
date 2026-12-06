<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use InvalidArgumentException;
use OpenHosting\Support\EmailValidator;

/**
 * Normalises the two identifiers a panel account is stored with.
 *
 * Usernames are lowercased and restricted to what the panel can also show in a
 * log line: dot, dash and underscore for `first.last`-style names.
 */
final class AccountValidator
{
    public const USERNAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{2,63}$/';

    public const ROLES = ['admin', 'site-manager', 'user'];

    /**
     * @throws InvalidArgumentException
     */
    public static function assertUsername(string $username): string
    {
        $normalised = strtolower(trim($username));

        if (preg_match(self::USERNAME_PATTERN, $normalised) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid username "%s": use 3-64 lowercase letters, digits, dot, dash or underscore.',
                $username,
            ));
        }

        return $normalised;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertEmail(string $email): string
    {
        return strtolower(EmailValidator::assert($email));
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertRole(string $role): string
    {
        $normalised = strtolower(trim($role));

        if (!in_array($normalised, self::ROLES, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown role "%s"; pick one of: %s.',
                $role,
                implode(', ', self::ROLES),
            ));
        }

        return $normalised;
    }
}

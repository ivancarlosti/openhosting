<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use InvalidArgumentException;

/**
 * The password rules from `docs/security.md`, in one place so the setup
 * wizard, `ohctl user:create` and the tests cannot drift apart.
 *
 * Length carries most of the weight (>= 12 characters); the character-class
 * rule only rejects all-digit or all-letter secrets.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;

    public const MAX_LENGTH = 200;

    /**
     * @return list<string> human readable problems, empty when acceptable
     */
    public static function problems(string $password, string $username = '', string $email = ''): array
    {
        $problems = [];
        $length = mb_strlen($password);

        if ($length < self::MIN_LENGTH) {
            $problems[] = sprintf('use at least %d characters', self::MIN_LENGTH);
        }

        if ($length > self::MAX_LENGTH) {
            $problems[] = sprintf('use at most %d characters', self::MAX_LENGTH);
        }

        if (
            preg_match('/[A-Za-z]/', $password) !== 1
            || preg_match('/[0-9]/', $password) !== 1
        ) {
            $problems[] = 'mix letters with digits or symbols';
        }

        $lower = mb_strtolower($password);

        if ($username !== '' && $lower === mb_strtolower($username)) {
            $problems[] = 'do not reuse the username';
        }

        if ($email !== '' && $lower === mb_strtolower($email)) {
            $problems[] = 'do not reuse the e-mail address';
        }

        return $problems;
    }

    public static function accepts(string $password, string $username = '', string $email = ''): bool
    {
        return self::problems($password, $username, $email) === [];
    }

    /**
     * @throws InvalidArgumentException when the password is rejected
     */
    public static function assert(string $password, string $username = '', string $email = ''): string
    {
        $problems = self::problems($password, $username, $email);

        if ($problems !== []) {
            throw new InvalidArgumentException('Weak password: ' . implode('; ', $problems) . '.');
        }

        return $password;
    }
}

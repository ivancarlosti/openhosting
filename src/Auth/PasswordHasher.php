<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

/**
 * argon2id when the PHP build provides it (the installer requires
 * `php8.5-*` with argon2 support), bcrypt as the portable fallback.
 *
 * `needsRehash()` keeps an old bcrypt hash working while quietly upgrading it
 * on the next successful sign-in.
 */
final class PasswordHasher
{
    public function hash(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    public function verify(string $password, string $hash): bool
    {
        return $hash !== '' && password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return $hash !== '' && password_needs_rehash($hash, self::algorithm());
    }

    public static function algorithm(): string
    {
        if (defined('PASSWORD_ARGON2ID') && in_array(PASSWORD_ARGON2ID, password_algos(), true)) {
            return PASSWORD_ARGON2ID;
        }

        return PASSWORD_DEFAULT;
    }
}

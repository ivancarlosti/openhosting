<?php

declare(strict_types=1);

namespace OpenHosting\Support;

/**
 * E-mail addresses reach both certbot arguments and the panel database, so they
 * are validated before they are used anywhere.
 */
final class EmailValidator
{
    public static function isValid(string $email): bool
    {
        if ($email === '' || strlen($email) > 190) {
            return false;
        }

        if (preg_match('/[\s,;<>()"\\\\]/', $email) === 1) {
            return false;
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function assert(string $email): string
    {
        $normalised = trim($email);

        if (!self::isValid($normalised)) {
            throw new \InvalidArgumentException(sprintf('Invalid e-mail address: "%s".', $email));
        }

        return $normalised;
    }
}

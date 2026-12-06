<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

/**
 * Double-submit tokens are not enough here: the token lives in the session and
 * every mutating request (`POST /login`, `POST /setup`, `POST /logout`) has to
 * present it as `_token`, which a cross-site form cannot read.
 */
final class Csrf
{
    public const FIELD = '_token';

    public static function isValid(Session $session, ?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        $expected = $session->csrfToken();

        return $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * The message is deliberately explicit: a stale tab should tell the
     * operator to reload, not fail silently.
     */
    public static function failureMessage(): string
    {
        return 'The form expired or the security token did not match. Reload the page and try again.';
    }
}

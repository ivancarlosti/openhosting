<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use SessionHandlerInterface;

/**
 * The real session backend.
 *
 * Cookie and `php.ini` hardening happens here rather than in `install.sh`, so a
 * hand-started `php -S` inherits the same flags as the FPM pool:
 * `HttpOnly`, `Secure`, `SameSite=Lax`, strict mode, cookies only, no
 * transparent sid, and a panel-specific cookie name so the panel never
 * collides with a hosted site on the same origin.
 *
 * When the panel database is unreachable the handler is `null` and PHP falls
 * back to its file sessions: an operator still gets the login form (and the
 * error page) instead of a broken page.
 */
final class PhpSessionStorage implements SessionStorage
{
    public const COOKIE_NAME = 'OHPANELID';

    public function __construct(private readonly ?SessionHandlerInterface $handler = null)
    {
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if ($this->handler !== null) {
            session_set_save_handler($this->handler, true);
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.sid_bits_per_character', '4');

        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    public function id(): string
    {
        $id = session_id();

        return is_string($id) ? $id : '';
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $data = [];

        foreach ($_SESSION as $key => $value) {
            if (is_string($key)) {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function write(array $data): void
    {
        $_SESSION = $data;
    }

    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function destroy(): void
    {
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
}

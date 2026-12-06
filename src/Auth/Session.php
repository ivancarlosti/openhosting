<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Authenticated state on top of a `SessionStorage`.
 *
 * What is stored is intentionally tiny - id, username, role and the CSRF token
 * - so a role change or a deleted account takes effect at the next request
 * instead of living on in a session blob.
 *
 * Two clocks run at once: 2 hours of idleness and 12 hours since sign-in, per
 * `docs/security.md`. The id is rotated every 30 minutes on top of the
 * mandatory rotation at sign-in.
 */
final class Session
{
    public const IDLE_TIMEOUT = 7200;

    public const ABSOLUTE_TIMEOUT = 43200;

    public const ROTATE_INTERVAL = 1800;

    private const KEY_CREATED_AT = 'created_at';

    private const KEY_LAST_ACTIVITY = 'last_activity';

    private const KEY_ROTATED_AT = 'rotated_at';

    private const KEY_USER_ID = 'user_id';

    private const KEY_USERNAME = 'username';

    private const KEY_ROLE = 'role';

    private const KEY_CSRF = 'csrf';

    private const KEY_FLASH = 'flash';

    private const KEY_PENDING_2FA = 'pending_2fa_user';

    private const KEY_PENDING_2FA_AT = 'pending_2fa_at';

    private const KEY_PENDING_TOTP_SECRET = 'pending_totp_secret';

    /** A first-factor success is only useful for this long. */
    public const PENDING_2FA_TIMEOUT = 300;

    /**
     * @param Closure(): DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly SessionStorage $storage,
        private readonly ?Closure $clock = null,
    ) {
    }

    public function start(): void
    {
        $this->storage->start();
        $data = $this->storage->read();

        if (self::userIdOf($data) === null) {
            return;
        }

        $now = $this->timestamp();

        if ($this->isExpired($data, $now)) {
            $this->storage->destroy();

            return;
        }

        $this->touch($data, $now);
    }

    public function id(): string
    {
        return $this->storage->id();
    }

    public function isAuthenticated(): bool
    {
        return $this->userId() !== null;
    }

    public function userId(): ?int
    {
        return self::userIdOf($this->storage->read());
    }

    public function username(): ?string
    {
        $data = $this->storage->read();

        return self::stringOf($data[self::KEY_USERNAME] ?? null);
    }

    public function role(): ?string
    {
        $data = $this->storage->read();

        return self::stringOf($data[self::KEY_ROLE] ?? null);
    }

    public function login(User $user): void
    {
        // The old id is destroyed by the storage, so nothing that was in the
        // pre-login session survives the privilege change.
        $this->storage->regenerate();
        $now = $this->timestamp();

        $this->storage->write([
            self::KEY_CREATED_AT => $now,
            self::KEY_LAST_ACTIVITY => $now,
            self::KEY_ROTATED_AT => $now,
            self::KEY_USER_ID => $user->id,
            self::KEY_USERNAME => $user->username,
            self::KEY_ROLE => $user->role,
            self::KEY_CSRF => bin2hex(random_bytes(32)),
        ]);
    }

    public function setPendingTwoFactor(int $userId): void
    {
        $data = $this->storage->read();
        $data[self::KEY_PENDING_2FA] = $userId;
        $data[self::KEY_PENDING_2FA_AT] = $this->timestamp();
        $this->storage->write($data);
    }

    public function pendingTwoFactorUserId(): ?int
    {
        $data = $this->storage->read();
        $userId = self::intOf($data[self::KEY_PENDING_2FA] ?? null);
        $at = self::intOf($data[self::KEY_PENDING_2FA_AT] ?? null);

        if ($userId === null || $at === null) {
            return null;
        }

        if ($this->timestamp() - $at > self::PENDING_2FA_TIMEOUT) {
            $this->clearPendingTwoFactor();

            return null;
        }

        return $userId;
    }

    public function clearPendingTwoFactor(): void
    {
        $data = $this->storage->read();
        unset($data[self::KEY_PENDING_2FA], $data[self::KEY_PENDING_2FA_AT]);
        $this->storage->write($data);
    }

    public function setPendingTotpSecret(string $secret): void
    {
        $data = $this->storage->read();
        $data[self::KEY_PENDING_TOTP_SECRET] = $secret;
        $this->storage->write($data);
    }

    public function pendingTotpSecret(): ?string
    {
        return self::stringOf($this->storage->read()[self::KEY_PENDING_TOTP_SECRET] ?? null);
    }

    public function clearPendingTotpSecret(): void
    {
        $data = $this->storage->read();
        unset($data[self::KEY_PENDING_TOTP_SECRET]);
        $this->storage->write($data);
    }

    public function logout(): void
    {
        $this->storage->destroy();
    }

    public function csrfToken(): string
    {
        $data = $this->storage->read();
        $token = self::stringOf($data[self::KEY_CSRF] ?? null);

        if ($token !== null) {
            return $token;
        }

        $token = bin2hex(random_bytes(32));
        $data[self::KEY_CSRF] = $token;
        $this->storage->write($data);

        return $token;
    }

    public function rotateCsrf(): string
    {
        $data = $this->storage->read();
        $token = bin2hex(random_bytes(32));
        $data[self::KEY_CSRF] = $token;
        $this->storage->write($data);

        return $token;
    }

    public function flash(string $type, string $message): void
    {
        $data = $this->storage->read();
        $data[self::KEY_FLASH] = ['type' => $type, 'message' => $message];
        $this->storage->write($data);
    }

    /**
     * @return array{type: string, message: string}|null
     */
    public function consumeFlash(): ?array
    {
        $data = $this->storage->read();
        $flash = $data[self::KEY_FLASH] ?? null;
        unset($data[self::KEY_FLASH]);

        if (!is_array($flash)) {
            return null;
        }

        $type = self::stringOf($flash['type'] ?? null);
        $message = self::stringOf($flash['message'] ?? null);

        if ($type === null || $message === null) {
            return null;
        }

        $this->storage->write($data);

        return ['type' => $type, 'message' => $message];
    }

    public function expiresAt(): ?DateTimeImmutable
    {
        $created = self::intOf($this->storage->read()[self::KEY_CREATED_AT] ?? null);

        if ($created === null) {
            return null;
        }

        return (new DateTimeImmutable('@' . $created))
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('+' . self::ABSOLUTE_TIMEOUT . ' seconds');
    }

    public function now(): DateTimeImmutable
    {
        $clock = $this->clock;

        return $clock === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : $clock();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function isExpired(array $data, int $now): bool
    {
        $created = self::intOf($data[self::KEY_CREATED_AT] ?? null);
        $activity = self::intOf($data[self::KEY_LAST_ACTIVITY] ?? null);

        if ($created === null || $activity === null) {
            return true;
        }

        return $now - $activity > self::IDLE_TIMEOUT || $now - $created > self::ABSOLUTE_TIMEOUT;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function touch(array $data, int $now): void
    {
        $data[self::KEY_LAST_ACTIVITY] = $now;
        $rotated = self::intOf($data[self::KEY_ROTATED_AT] ?? null);

        if ($rotated === null || $now - $rotated >= self::ROTATE_INTERVAL) {
            $this->storage->write($data);
            $this->storage->regenerate();
            $data[self::KEY_ROTATED_AT] = $now;
        }

        $this->storage->write($data);
    }

    private function timestamp(): int
    {
        return $this->now()->getTimestamp();
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function userIdOf(array $data): ?int
    {
        return self::intOf($data[self::KEY_USER_ID] ?? null);
    }

    private static function intOf(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function stringOf(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}

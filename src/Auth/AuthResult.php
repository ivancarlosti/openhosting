<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use DateTimeImmutable;

/**
 * The outcome of one sign-in attempt.
 *
 * Deliberately coarse: a caller can only tell "in", "no" or "later", so the
 * login form cannot be used to enumerate usernames.
 */
final class AuthResult
{
    private const STATUS_SUCCESS = 'success';

    private const STATUS_INVALID = 'invalid';

    private const STATUS_LOCKED = 'locked';

    private const STATUS_TOTP = 'totp';

    private function __construct(
        public readonly string $status,
        public readonly ?User $user = null,
        public readonly ?DateTimeImmutable $lockedUntil = null,
    ) {
    }

    public static function success(User $user): self
    {
        return new self(self::STATUS_SUCCESS, $user);
    }

    public static function invalid(): self
    {
        return new self(self::STATUS_INVALID);
    }

    public static function locked(DateTimeImmutable $until): self
    {
        return new self(self::STATUS_LOCKED, null, $until);
    }

    public static function totpRequired(User $user): self
    {
        return new self(self::STATUS_TOTP, $user);
    }

    public function isSuccess(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }

    public function isLocked(): bool
    {
        return $this->status === self::STATUS_LOCKED;
    }

    public function isTotpRequired(): bool
    {
        return $this->status === self::STATUS_TOTP;
    }

    /**
     * Minutes until the lock expires, rounded up, for the message shown to the
     * operator ("try again in 15 minutes").
     */
    public function minutesRemaining(DateTimeImmutable $now): int
    {
        if ($this->lockedUntil === null) {
            return 0;
        }

        $seconds = $this->lockedUntil->getTimestamp() - $now->getTimestamp();

        return $seconds <= 0 ? 0 : (int) ceil($seconds / 60);
    }
}

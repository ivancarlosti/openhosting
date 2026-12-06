<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * One `users` row.
 *
 * Immutable on purpose: `AuthService` reads a user, decides, writes, and a
 * stale instance can therefore never be used to skip a lockout check.
 */
final class User
{
    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly string $email,
        public readonly string $passwordHash,
        public readonly string $role,
        public readonly string $status,
        public readonly int $failedLoginAttempts = 0,
        public readonly ?DateTimeImmutable $lockedUntil = null,
        public readonly ?DateTimeImmutable $lastLoginAt = null,
        public readonly bool $totpEnabled = false,
        public readonly ?string $totpSecret = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            username: (string) ($row['username'] ?? ''),
            email: (string) ($row['email'] ?? ''),
            passwordHash: (string) ($row['password_hash'] ?? ''),
            role: (string) ($row['role'] ?? 'user'),
            status: (string) ($row['status'] ?? 'active'),
            failedLoginAttempts: (int) ($row['failed_login_attempts'] ?? 0),
            lockedUntil: self::timestamp($row['locked_until'] ?? null),
            lastLoginAt: self::timestamp($row['last_login_at'] ?? null),
            totpEnabled: (int) ($row['totp_enabled'] ?? 0) === 1,
            totpSecret: is_string($row['totp_secret'] ?? null) && $row['totp_secret'] !== '' ? $row['totp_secret'] : null,
        );
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isLocked(DateTimeImmutable $now): bool
    {
        return $this->lockedUntil !== null && $this->lockedUntil > $now;
    }

    /**
     * `users` stores UTC; MariaDB hands back `Y-m-d H:i:s` and SQLite the same
     * string, so both drivers parse here without a per-driver branch.
     */
    private static function timestamp(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            return null;
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }
    }
}

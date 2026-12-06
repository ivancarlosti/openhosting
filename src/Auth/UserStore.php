<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use DateTimeImmutable;

/**
 * Everything `AuthService` needs from the `users` table.
 *
 * Kept as an interface so the lockout and rehash rules can be tested with an
 * in-memory store, exactly as `tests/Support/ArraySessionStorage` does for
 * sessions.
 */
interface UserStore
{
    public function count(): int;

    public function findById(int $id): ?User;

    public function findByLogin(string $login): ?User;

    public function create(string $username, string $email, string $passwordHash, string $role): User;

    public function recordFailure(int $userId, int $attempts, ?DateTimeImmutable $lockedUntil): void;

    public function recordSuccess(int $userId, DateTimeImmutable $at): void;

    public function updatePasswordHash(int $userId, string $passwordHash): void;

    public function setTotp(int $userId, ?string $secret, bool $enabled): void;
}

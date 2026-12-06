<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Support;

use DateTimeImmutable;
use OpenHosting\Auth\User;
use OpenHosting\Auth\UserStore;

/**
 * In-memory `users` table for the auth tests: the same contract as
 * `UserRepository`, without MariaDB and without a container.
 */
final class InMemoryUserStore implements UserStore
{
    /**
     * @var array<int, User>
     */
    private array $users = [];

    private int $nextId = 1;

    public function count(): int
    {
        return count($this->users);
    }

    public function findById(int $id): ?User
    {
        return $this->users[$id] ?? null;
    }

    public function findByLogin(string $login): ?User
    {
        foreach ($this->users as $user) {
            if ($user->username === $login || $user->email === $login) {
                return $user;
            }
        }

        return null;
    }

    public function create(string $username, string $email, string $passwordHash, string $role): User
    {
        $user = new User(
            id: $this->nextId++,
            username: $username,
            email: $email,
            passwordHash: $passwordHash,
            role: $role,
            status: 'active',
        );
        $this->users[$user->id] = $user;

        return $user;
    }

    public function recordFailure(int $userId, int $attempts, ?DateTimeImmutable $lockedUntil): void
    {
        $this->replace($userId, static fn (User $user): User => new User(
            id: $user->id,
            username: $user->username,
            email: $user->email,
            passwordHash: $user->passwordHash,
            role: $user->role,
            status: $user->status,
            failedLoginAttempts: $attempts,
            lockedUntil: $lockedUntil,
            lastLoginAt: $user->lastLoginAt,
            totpEnabled: $user->totpEnabled,
            totpSecret: $user->totpSecret,
        ));
    }

    public function recordSuccess(int $userId, DateTimeImmutable $at): void
    {
        $this->replace($userId, static fn (User $user): User => new User(
            id: $user->id,
            username: $user->username,
            email: $user->email,
            passwordHash: $user->passwordHash,
            role: $user->role,
            status: $user->status,
            failedLoginAttempts: 0,
            lockedUntil: null,
            lastLoginAt: $at,
            totpEnabled: $user->totpEnabled,
            totpSecret: $user->totpSecret,
        ));
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $this->replace($userId, static fn (User $user): User => new User(
            id: $user->id,
            username: $user->username,
            email: $user->email,
            passwordHash: $passwordHash,
            role: $user->role,
            status: $user->status,
            failedLoginAttempts: $user->failedLoginAttempts,
            lockedUntil: $user->lockedUntil,
            lastLoginAt: $user->lastLoginAt,
            totpEnabled: $user->totpEnabled,
            totpSecret: $user->totpSecret,
        ));
    }

    public function setTotp(int $userId, ?string $secret, bool $enabled): void
    {
        $this->replace($userId, static fn (User $user): User => new User(
            id: $user->id,
            username: $user->username,
            email: $user->email,
            passwordHash: $user->passwordHash,
            role: $user->role,
            status: $user->status,
            failedLoginAttempts: $user->failedLoginAttempts,
            lockedUntil: $user->lockedUntil,
            lastLoginAt: $user->lastLoginAt,
            totpEnabled: $enabled,
            totpSecret: $enabled ? $secret : null,
        ));
    }

    public function disable(int $userId): void
    {
        $this->replace($userId, static fn (User $user): User => new User(
            id: $user->id,
            username: $user->username,
            email: $user->email,
            passwordHash: $user->passwordHash,
            role: $user->role,
            status: 'disabled',
            failedLoginAttempts: $user->failedLoginAttempts,
            lockedUntil: $user->lockedUntil,
            lastLoginAt: $user->lastLoginAt,
            totpEnabled: $user->totpEnabled,
            totpSecret: $user->totpSecret,
        ));
    }

    /**
     * @param callable(User): User $change
     */
    private function replace(int $userId, callable $change): void
    {
        $user = $this->users[$userId] ?? null;

        if ($user !== null) {
            $this->users[$userId] = $change($user);
        }
    }
}

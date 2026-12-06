<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Sign-in rules from `docs/security.md`: argon2id verification, a lockout after
 * `MAX_ATTEMPTS` failures, silent rehash of legacy hashes and a generic failure
 * for every "no" answer.
 *
 * The clock is injected so lockouts can be tested without sleeping.
 */
final class AuthService
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    /**
     * A real bcrypt hash of a random string. Verifying against it when the
     * account does not exist keeps the "unknown user" answer as slow as the
     * "wrong password" one.
     */
    private const DUMMY_HASH = '$2y$10$N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy';

    /**
     * @param Closure(): DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly UserStore $users,
        private readonly PasswordHasher $hasher = new PasswordHasher(),
        private readonly ?Closure $clock = null,
    ) {
    }

    /**
     * @param Closure(): DateTimeImmutable|null $clock
     */
    public static function open(PDO $pdo, ?Closure $clock = null): self
    {
        return new self(new UserRepository($pdo), new PasswordHasher(), $clock);
    }

    public function now(): DateTimeImmutable
    {
        $clock = $this->clock;

        return $clock === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : $clock();
    }

    public function hasAccounts(): bool
    {
        return $this->users->count() > 0;
    }

    /**
     * Re-read the account for a live session; null means it was deleted while
     * the session was still valid, and the caller must sign the session out.
     */
    public function user(int $id): ?User
    {
        return $this->users->findById($id);
    }

    public function attempt(string $login, string $password): AuthResult
    {
        $now = $this->now();
        $user = $login === '' || $password === '' ? null : $this->users->findByLogin($login);

        if ($user === null) {
            $this->wastePasswordTime($password);

            return AuthResult::invalid();
        }

        if ($user->isLocked($now)) {
            return AuthResult::locked($user->lockedUntil ?? $now);
        }

        if (!$user->isActive()) {
            $this->wastePasswordTime($password);

            return AuthResult::invalid();
        }

        if (!$this->hasher->verify($password, $user->passwordHash)) {
            // An expired lock starts a fresh window instead of locking on the
            // very next typo.
            $attempts = $user->lockedUntil === null ? $user->failedLoginAttempts : 0;
            $attempts++;

            if ($attempts >= self::MAX_ATTEMPTS) {
                $until = $now->modify('+' . self::LOCK_MINUTES . ' minutes');
                $this->users->recordFailure($user->id, 0, $until);

                return AuthResult::locked($until);
            }

            $this->users->recordFailure($user->id, $attempts, null);

            return AuthResult::invalid();
        }

        if ($this->hasher->needsRehash($user->passwordHash)) {
            $this->users->updatePasswordHash($user->id, $this->hasher->hash($password));
        }

        $this->users->recordSuccess($user->id, $now);

        return AuthResult::success($user);
    }

    /**
     * @param string $role one of `AccountValidator::ROLES`
     *
     * @throws InvalidArgumentException when the account data is rejected
     */
    public function createAccount(string $username, string $email, string $password, string $role = 'admin'): User
    {
        $username = AccountValidator::assertUsername($username);
        $email = AccountValidator::assertEmail($email);
        $role = AccountValidator::assertRole($role);
        PasswordPolicy::assert($password, $username, $email);

        return $this->users->create($username, $email, $this->hasher->hash($password), $role);
    }

    /**
     * The setup wizard is only useful while the panel has no account at all;
     * this re-checks that (and lets a duplicate e-mail surface as a plain
     * refusal instead of an unhandled driver exception).
     */
    public function createFirstAccount(string $username, string $email, string $password): User
    {
        if ($this->hasAccounts()) {
            throw new InvalidArgumentException('This panel already has an account; sign in instead.');
        }

        return $this->createAccount($username, $email, $password, 'admin');
    }

    /**
     * Verify against a throw-away hash so "no such user" costs the same as
     * "wrong password". Only the time matters; a match is impossible because
     * DUMMY_HASH is not derived from any usable password.
     */
    private function wastePasswordTime(string $password): void
    {
        if (password_verify($password, self::DUMMY_HASH)) {
            throw new RuntimeException('The dummy password hash matched; it must be replaced with a hash of a random string.');
        }
    }
}

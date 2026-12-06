<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenHosting\Database\CredentialCipher;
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
        private readonly ?CredentialCipher $cipher = null,
    ) {
    }

    /**
     * @param Closure(): DateTimeImmutable|null $clock
     */
    public static function open(PDO $pdo, ?Closure $clock = null, ?CredentialCipher $cipher = null): self
    {
        return new self(new UserRepository($pdo), new PasswordHasher(), $clock, $cipher);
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
            return $this->recordFailure($user, $now);
        }

        if ($this->hasher->needsRehash($user->passwordHash)) {
            $this->users->updatePasswordHash($user->id, $this->hasher->hash($password));
        }

        if ($user->totpEnabled) {
            // The password is right, but the session is not authenticated
            // until the TOTP form is answered. last_login_at stays untouched
            // and a wrong code goes through the same lockout counter.
            return AuthResult::totpRequired($user);
        }

        $this->users->recordSuccess($user->id, $now);

        return AuthResult::success($user);
    }

    public function verifyTotp(User $user, string $code): AuthResult
    {
        $now = $this->now();

        if ($user->isLocked($now)) {
            return AuthResult::locked($user->lockedUntil ?? $now);
        }

        $secret = $this->totpSecret($user);

        if ($secret === null || !Totp::verify($secret, $code, $now->getTimestamp())) {
            return $this->recordFailure($user, $now);
        }

        $this->users->recordSuccess($user->id, $now);

        return AuthResult::success($user);
    }

    public function enableTotp(int $userId, string $secret, string $code): bool
    {
        $user = $this->users->findById($userId);

        if ($user === null || $secret === '' || !Totp::verify($secret, $code, $this->now()->getTimestamp())) {
            return false;
        }

        $this->users->setTotp($userId, $this->protectSecret($secret), true);

        return true;
    }

    public function disableTotp(int $userId, string $password): bool
    {
        $user = $this->users->findById($userId);

        if ($user === null || !$this->hasher->verify($password, $user->passwordHash)) {
            return false;
        }

        $this->users->setTotp($userId, null, false);

        return true;
    }

    public function newTotpSecret(): string
    {
        return Totp::generateSecret();
    }

    public function totpUri(User $user, string $secret): string
    {
        return Totp::uri($secret, $user->username);
    }

    private function totpSecret(User $user): ?string
    {
        $secret = $user->totpSecret;

        if ($secret === null || $secret === '') {
            return null;
        }

        if (!str_starts_with($secret, 'v1:')) {
            // Legacy/plaintext secret from before encryption was enforced.
            return $secret;
        }

        if ($this->cipher === null) {
            throw new RuntimeException('TOTP is enabled but APP_KEY is not available to decrypt its secret.');
        }

        return $this->cipher->decrypt($secret);
    }

    private function protectSecret(string $secret): string
    {
        return $this->cipher === null ? $secret : $this->cipher->encrypt($secret);
    }

    private function recordFailure(User $user, DateTimeImmutable $now): AuthResult
    {
        // An expired lock starts a fresh window instead of locking on the very
        // next typo.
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

<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/**
 * The `users` table, written in the subset of SQL that SQLite can replay:
 * no `ON DUPLICATE KEY UPDATE` and no database-side time functions, so the
 * lockout and failed-login counters can be unit tested without MariaDB.
 */
final class UserRepository implements UserStore
{
    private const COLUMNS = 'id, username, email, password_hash, role, status,'
        . ' failed_login_attempts, locked_until, last_login_at, totp_secret, totp_enabled';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function count(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM users');
        $count = $statement === false ? 0 : $statement->fetchColumn();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function findById(int $id): ?User
    {
        $statement = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM users WHERE id = :id');
        $statement->execute(['id' => $id]);

        return self::first($statement->fetch());
    }

    public function findByLogin(string $login): ?User
    {
        $login = trim($login);

        if ($login === '') {
            return null;
        }

        // Two placeholders, not one reused: MySQL/MariaDB with
        // PDO::ATTR_EMULATE_PREPARES => false rejects a named parameter that
        // appears twice ("HY093 Invalid parameter number"), which SQLite happily
        // accepts - the smoke test against MariaDB caught this, not the unit test.
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE username = :username OR email = :email LIMIT 1',
        );
        $statement->execute(['username' => $login, 'email' => $login]);

        return self::first($statement->fetch());
    }

    /**
     * @return list<User>
     */
    public function all(): array
    {
        $statement = $this->pdo->query('SELECT ' . self::COLUMNS . ' FROM users ORDER BY username');
        $users = [];

        foreach ($statement === false ? [] : $statement->fetchAll() as $row) {
            if (is_array($row)) {
                $users[] = User::fromRow($row);
            }
        }

        return $users;
    }

    public function countAdmins(): int
    {
        $statement = $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'");
        $count = $statement === false ? 0 : $statement->fetchColumn();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function delete(int $id): void
    {
        $statement = $this->pdo->prepare('DELETE FROM users WHERE id = :id');
        $statement->execute(['id' => $id]);
    }

    public function setRole(int $id, string $role): void
    {
        $statement = $this->pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
        $statement->execute(['role' => $role, 'id' => $id]);
    }

    public function setStatus(int $id, string $status): void
    {
        $statement = $this->pdo->prepare('UPDATE users SET status = :status WHERE id = :id');
        $statement->execute(['status' => $status, 'id' => $id]);
    }

    public function create(string $username, string $email, string $passwordHash, string $role): User
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (username, email, password_hash, role, status)'
            . ' VALUES (:username, :email, :password_hash, :role, :status)',
        );
        $statement->execute([
            'username' => $username,
            'email' => $email,
            'password_hash' => $passwordHash,
            'role' => $role,
            'status' => 'active',
        ]);

        $id = $this->pdo->lastInsertId();
        $user = is_numeric($id) ? $this->findById((int) $id) : null;

        if ($user === null) {
            throw new RuntimeException('The account was created but could not be read back.');
        }

        return $user;
    }

    public function recordFailure(int $userId, int $attempts, ?DateTimeImmutable $lockedUntil): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users SET failed_login_attempts = :attempts, locked_until = :locked_until WHERE id = :id',
        );
        $statement->execute([
            'attempts' => $attempts,
            'locked_until' => self::format($lockedUntil),
            'id' => $userId,
        ]);
    }

    public function recordSuccess(int $userId, DateTimeImmutable $at): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users SET failed_login_attempts = 0, locked_until = NULL, last_login_at = :at WHERE id = :id',
        );
        $statement->execute(['at' => self::format($at), 'id' => $userId]);
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $statement = $this->pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
        $statement->execute(['password_hash' => $passwordHash, 'id' => $userId]);
    }

    public function setTotp(int $userId, ?string $secret, bool $enabled): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users SET totp_secret = :secret, totp_enabled = :enabled WHERE id = :id',
        );
        $statement->execute([
            'secret' => $enabled ? $secret : null,
            'enabled' => $enabled ? 1 : 0,
            'id' => $userId,
        ]);
    }

    private static function first(mixed $row): ?User
    {
        return is_array($row) ? User::fromRow($row) : null;
    }

    private static function format(?DateTimeImmutable $moment): ?string
    {
        return $moment?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}

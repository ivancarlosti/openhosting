<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use OpenHosting\Auth\UserRepository;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * The repository runs against SQLite here instead of MariaDB, which is the
 * point of keeping its SQL portable: the lockout bookkeeping is covered by unit
 * tests that need no database server.
 */
final class UserRepositoryTest extends TestCase
{
    private PDO $pdo;

    private UserRepository $users;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }

        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'user',
    status TEXT NOT NULL DEFAULT 'active',
    failed_login_attempts INTEGER NOT NULL DEFAULT 0,
    locked_until TEXT NULL,
    last_login_at TEXT NULL,
    totp_secret TEXT NULL,
    totp_enabled INTEGER NOT NULL DEFAULT 0
)
SQL);
        $this->users = new UserRepository($this->pdo);
    }

    public function testCreateAndFind(): void
    {
        $created = $this->users->create('admin', 'admin@example.com', 'hash', 'admin');

        self::assertGreaterThan(0, $created->id);
        self::assertSame('admin', $created->role);
        self::assertSame('active', $created->status);

        $found = $this->users->findById($created->id);

        self::assertSame('admin', $found?->username);
        self::assertSame('admin@example.com', $found?->email);
        self::assertSame(1, $this->users->count());
    }

    public function testFindByLoginMatchesUsernameOrEmail(): void
    {
        $this->users->create('jane', 'jane@example.com', 'hash', 'user');

        self::assertSame('jane', $this->users->findByLogin('jane')?->username);
        self::assertSame('jane', $this->users->findByLogin('jane@example.com')?->username);
        self::assertSame('jane', $this->users->findByLogin('  jane  ')?->username);
        self::assertNull($this->users->findByLogin('ghost'));
        self::assertNull($this->users->findByLogin(''));
    }

    public function testMissingIdsReturnNull(): void
    {
        self::assertNull($this->users->findById(42));
        self::assertSame(0, $this->users->count());
    }

    public function testRecordFailureStoresTheLockInUtc(): void
    {
        $user = $this->users->create('admin', 'admin@example.com', 'hash', 'admin');
        $until = new DateTimeImmutable('2026-05-15 12:15:00', new DateTimeZone('Europe/Madrid'));

        $this->users->recordFailure($user->id, 0, $until);

        $stored = $this->users->findById($user->id);
        self::assertSame(0, $stored?->failedLoginAttempts);
        self::assertSame($until->getTimestamp(), $stored?->lockedUntil?->getTimestamp());
        self::assertTrue($stored?->isLocked(new DateTimeImmutable('2026-05-15 10:00:00', new DateTimeZone('UTC'))) ?? false);
    }

    public function testRecordSuccessClearsTheLockAndStoresTheLoginTime(): void
    {
        $user = $this->users->create('admin', 'admin@example.com', 'hash', 'admin');
        $this->users->recordFailure($user->id, 4, new DateTimeImmutable('2026-05-15 12:00:00'));
        $at = new DateTimeImmutable('2026-05-15 11:00:00', new DateTimeZone('UTC'));

        $this->users->recordSuccess($user->id, $at);

        $stored = $this->users->findById($user->id);
        self::assertSame(0, $stored?->failedLoginAttempts);
        self::assertNull($stored?->lockedUntil);
        self::assertSame($at->getTimestamp(), $stored?->lastLoginAt?->getTimestamp());
    }

    public function testUpdatePasswordHashReplacesTheStoredHash(): void
    {
        $user = $this->users->create('admin', 'admin@example.com', 'old', 'admin');

        $this->users->updatePasswordHash($user->id, 'new');

        self::assertSame('new', $this->users->findById($user->id)?->passwordHash);
    }

    public function testDuplicateUsernamesAreRejectedByTheDatabase(): void
    {
        $this->users->create('admin', 'admin@example.com', 'hash', 'admin');

        $this->expectException(PDOException::class);

        $this->users->create('admin', 'other@example.com', 'hash', 'admin');
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\PasswordHasher;
use OpenHosting\Auth\User;
use OpenHosting\Tests\Support\InMemoryUserStore;
use PHPUnit\Framework\TestCase;

final class AuthServiceTest extends TestCase
{
    private const PASSWORD = 'correct horse 42';

    private InMemoryUserStore $users;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserStore();
        $this->now = new DateTimeImmutable('2026-05-15 10:00:00', new DateTimeZone('UTC'));
    }

    public function testSuccessfulSignInResetsTheFailureCounter(): void
    {
        $user = $this->user();
        $this->users->recordFailure($user->id, 2, null);

        $result = $this->auth()->attempt('admin', self::PASSWORD);

        self::assertTrue($result->isSuccess());
        self::assertSame($user->id, $result->user?->id);
        self::assertSame(0, $this->users->findById($user->id)?->failedLoginAttempts);
        self::assertSame($this->now->getTimestamp(), $this->users->findById($user->id)?->lastLoginAt?->getTimestamp());
    }

    public function testSignInAcceptsTheEmailAddress(): void
    {
        $this->user();

        self::assertTrue($this->auth()->attempt('admin@example.com', self::PASSWORD)->isSuccess());
    }

    public function testWrongPasswordCountsAnAttempt(): void
    {
        $user = $this->user();

        $result = $this->auth()->attempt('admin', 'nope');

        self::assertFalse($result->isSuccess());
        self::assertSame('invalid', $result->status);
        self::assertSame(1, $this->users->findById($user->id)?->failedLoginAttempts);
        self::assertNull($this->users->findById($user->id)?->lockedUntil);
    }

    public function testFiveFailuresLockTheAccountForFifteenMinutes(): void
    {
        $this->user();
        $auth = $this->auth();

        for ($i = 1; $i <= AuthService::MAX_ATTEMPTS - 1; $i++) {
            self::assertFalse($auth->attempt('admin', 'nope')->isLocked());
        }

        $locked = $auth->attempt('admin', 'nope');

        self::assertTrue($locked->isLocked());
        self::assertSame(15, $locked->minutesRemaining($this->now));
    }

    public function testALockedAccountRejectsTheCorrectPassword(): void
    {
        $this->user();
        $auth = $this->auth();

        for ($i = 0; $i < AuthService::MAX_ATTEMPTS; $i++) {
            $auth->attempt('admin', 'nope');
        }

        $result = $auth->attempt('admin', self::PASSWORD);

        self::assertTrue($result->isLocked());
        self::assertNull($result->user);
        self::assertSame(15, $result->minutesRemaining($this->now));
    }

    public function testTheAccountWorksAgainWhenTheLockExpires(): void
    {
        $this->user();
        $auth = $this->auth();

        for ($i = 0; $i < AuthService::MAX_ATTEMPTS; $i++) {
            $auth->attempt('admin', 'nope');
        }

        $this->now = $this->now->modify('+16 minutes');

        self::assertTrue($auth->attempt('admin', self::PASSWORD)->isSuccess());
    }

    public function testAnExpiredLockStartsAFreshWindow(): void
    {
        $user = $this->user();
        $this->users->recordFailure($user->id, 0, $this->now->modify('-1 minute'));

        $auth = $this->auth();

        self::assertFalse($auth->attempt('admin', 'nope')->isLocked());
        self::assertSame(1, $this->users->findById($user->id)?->failedLoginAttempts);
    }

    public function testUnknownUsersAreRejectedWithoutRevealingThatTheyAreUnknown(): void
    {
        $result = $this->auth()->attempt('ghost', self::PASSWORD);

        self::assertFalse($result->isSuccess());
        self::assertSame('invalid', $result->status);
        self::assertNull($result->user);
    }

    public function testDisabledAccountsCannotSignIn(): void
    {
        $user = $this->user();
        $this->users->disable($user->id);

        self::assertFalse($this->auth()->attempt('admin', self::PASSWORD)->isSuccess());
    }

    public function testAnEmptyLoginIsRejectedWithoutTouchingTheDatabase(): void
    {
        $this->user();

        self::assertFalse($this->auth()->attempt('', self::PASSWORD)->isSuccess());
    }

    public function testALegacyBcryptHashIsUpgradedOnSignIn(): void
    {
        $hasher = new PasswordHasher();
        $legacy = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        $user = $this->users->create('admin', 'admin@example.com', $legacy, 'admin');

        self::assertTrue($this->auth()->attempt('admin', self::PASSWORD)->isSuccess());

        $stored = $this->users->findById($user->id)?->passwordHash ?? '';

        self::assertNotSame($legacy, $stored);
        self::assertTrue($hasher->verify(self::PASSWORD, $stored));
    }

    public function testHasAccountsFollowsTheStore(): void
    {
        self::assertFalse($this->auth()->hasAccounts());

        $this->user();

        self::assertTrue($this->auth()->hasAccounts());
    }

    public function testCreateAccountNormalisesTheIdentifiers(): void
    {
        $user = $this->auth()->createAccount('  Jane.Doe ', 'Jane@Example.COM', 'a-long-secret-1');

        self::assertSame('jane.doe', $user->username);
        self::assertSame('jane@example.com', $user->email);
        self::assertSame('admin', $user->role);
        self::assertSame('active', $user->status);
    }

    public function testCreateAccountRejectsAWeakPassword(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Weak password');

        $this->auth()->createAccount('jane', 'jane@example.com', 'short');
    }

    public function testCreateFirstAccountRefusesToOverwriteAnExistingPanel(): void
    {
        $this->user();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already has an account');

        $this->auth()->createFirstAccount('jane', 'jane@example.com', 'a-long-secret-1');
    }

    public function testCreateFirstAccountCreatesAnAdministrator(): void
    {
        $user = $this->auth()->createFirstAccount('jane', 'jane@example.com', 'a-long-secret-1');

        self::assertSame('admin', $user->role);
        self::assertTrue($this->auth()->attempt('jane', 'a-long-secret-1')->isSuccess());
    }

    public function testTheAccountIsReloadedForALiveSession(): void
    {
        $user = $this->user();

        self::assertSame($user->id, $this->auth()->user($user->id)?->id);
        self::assertNull($this->auth()->user(999));
    }

    private function auth(): AuthService
    {
        return new AuthService(
            $this->users,
            new PasswordHasher(),
            fn (): DateTimeImmutable => $this->now,
        );
    }

    private function user(): User
    {
        return $this->users->create(
            'admin',
            'admin@example.com',
            password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'admin',
        );
    }
}

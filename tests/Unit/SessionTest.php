<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use OpenHosting\Auth\Session;
use OpenHosting\Auth\User;
use OpenHosting\Tests\Support\ArraySessionStorage;
use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    private ArraySessionStorage $storage;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->storage = new ArraySessionStorage();
        $this->now = new DateTimeImmutable('2026-05-15 10:00:00', new DateTimeZone('UTC'));
    }

    public function testAnEmptySessionIsNotAuthenticated(): void
    {
        $session = $this->session();
        $session->start();

        self::assertTrue($this->storage->isStarted());
        self::assertFalse($session->isAuthenticated());
        self::assertNull($session->userId());
        self::assertNull($session->username());
    }

    public function testLoginRotatesTheIdAndStoresTheAccount(): void
    {
        $session = $this->session();
        $session->start();
        $before = $this->storage->id();

        $session->login($this->user());

        self::assertNotSame($before, $this->storage->id());
        self::assertSame(1, $this->storage->regenerations());
        self::assertTrue($session->isAuthenticated());
        self::assertSame(7, $session->userId());
        self::assertSame('admin', $session->username());
        self::assertSame('admin', $session->role());
    }

    public function testLogoutDestroysTheSession(): void
    {
        $session = $this->session();
        $session->login($this->user());
        $session->logout();

        self::assertTrue($this->storage->isDestroyed());
        self::assertFalse($session->isAuthenticated());
    }

    public function testIdleSessionsExpireAfterTwoHours(): void
    {
        $session = $this->session();
        $session->login($this->user());

        $this->advance(Session::IDLE_TIMEOUT + 1);
        $session->start();

        self::assertFalse($session->isAuthenticated());
        self::assertTrue($this->storage->isDestroyed());
    }

    public function testActivityKeepsTheSessionAlive(): void
    {
        $session = $this->session();
        $session->login($this->user());

        $this->advance(Session::IDLE_TIMEOUT - 60);
        $session->start();

        self::assertTrue($session->isAuthenticated());
    }

    public function testAbsoluteLifetimeEndsTheSessionEvenWhenActive(): void
    {
        $session = $this->session();
        $session->login($this->user());

        // Visit every 30 minutes: no idle timeout can trigger.
        for ($i = 0; $i < 25; $i++) {
            $this->advance(1800);
            $session->start();
        }

        self::assertFalse($session->isAuthenticated());
    }

    public function testTheIdIsRotatedEveryThirtyMinutes(): void
    {
        $session = $this->session();
        $session->login($this->user());
        $initial = $this->storage->id();

        $this->advance(Session::ROTATE_INTERVAL + 1);
        $session->start();

        self::assertTrue($session->isAuthenticated());
        self::assertNotSame($initial, $this->storage->id());
    }

    public function testAStaleSessionLeftoverWithoutTimestampsIsDiscarded(): void
    {
        $this->storage->seed(['user_id' => 7, 'username' => 'admin']);
        $session = $this->session();

        $session->start();

        self::assertFalse($session->isAuthenticated());
        self::assertTrue($this->storage->isDestroyed());
    }

    public function testFlashMessagesAreConsumedOnce(): void
    {
        $session = $this->session();
        $session->flash('info', 'Saved.');

        self::assertSame(['type' => 'info', 'message' => 'Saved.'], $session->consumeFlash());
        self::assertNull($session->consumeFlash());
    }

    public function testExpiresAtIsTwelveHoursAfterSignIn(): void
    {
        $session = $this->session();
        $session->login($this->user());

        self::assertSame(
            $this->now->getTimestamp() + Session::ABSOLUTE_TIMEOUT,
            $session->expiresAt()?->getTimestamp(),
        );
    }

    public function testPendingTwoFactorExpiresAfterFiveMinutesAndLoginClearsIt(): void
    {
        $session = $this->session();
        $session->setPendingTwoFactor(7);

        self::assertSame(7, $session->pendingTwoFactorUserId());

        $this->advance(Session::PENDING_2FA_TIMEOUT + 1);

        self::assertNull($session->pendingTwoFactorUserId());

        $session->setPendingTotpSecret('ABC234');
        self::assertSame('ABC234', $session->pendingTotpSecret());
        $session->clearPendingTotpSecret();
        self::assertNull($session->pendingTotpSecret());
    }

    private function session(): Session
    {
        return new Session(
            $this->storage,
            fn (): DateTimeImmutable => $this->now,
        );
    }

    private function advance(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }

    private function user(): User
    {
        return new User(
            id: 7,
            username: 'admin',
            email: 'admin@example.com',
            passwordHash: 'x',
            role: 'admin',
            status: 'active',
        );
    }
}

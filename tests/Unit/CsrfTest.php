<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Auth\Csrf;
use OpenHosting\Auth\Session;
use OpenHosting\Tests\Support\ArraySessionStorage;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(new ArraySessionStorage());
    }

    public function testAcceptsTheTokenIssuedForTheSession(): void
    {
        $token = $this->session->csrfToken();

        self::assertTrue(Csrf::isValid($this->session, $token));
        // The token is stable for the lifetime of the session.
        self::assertSame($token, $this->session->csrfToken());
    }

    public function testRejectsAMissingToken(): void
    {
        $this->session->csrfToken();

        self::assertFalse(Csrf::isValid($this->session, null));
        self::assertFalse(Csrf::isValid($this->session, ''));
    }

    public function testRejectsATokenFromAnotherSession(): void
    {
        $other = new Session(new ArraySessionStorage());
        $foreign = $other->csrfToken();

        self::assertFalse(Csrf::isValid($this->session, $foreign));
    }

    public function testRejectsATokenAfterRotation(): void
    {
        $token = $this->session->csrfToken();
        $rotated = $this->session->rotateCsrf();

        self::assertNotSame($token, $rotated);
        self::assertFalse(Csrf::isValid($this->session, $token));
        self::assertTrue(Csrf::isValid($this->session, $rotated));
    }

    public function testRejectsAPrefixOfTheRealToken(): void
    {
        $token = $this->session->csrfToken();

        self::assertFalse(Csrf::isValid($this->session, substr($token, 0, 8)));
    }

    public function testFailureMessageTellsTheOperatorToReload(): void
    {
        self::assertStringContainsString('Reload the page', Csrf::failureMessage());
    }
}

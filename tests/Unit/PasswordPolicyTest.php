<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use InvalidArgumentException;
use OpenHosting\Auth\PasswordPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testAcceptsALongMixedPassword(): void
    {
        self::assertTrue(PasswordPolicy::accepts('correct horse 42'));
        self::assertSame([], PasswordPolicy::problems('correct horse 42'));
    }

    public function testRejectsShortPasswords(): void
    {
        $problems = PasswordPolicy::problems('short1');

        self::assertFalse(PasswordPolicy::accepts('short1'));
        self::assertSame(['use at least 12 characters'], $problems);
    }

    public function testRejectsSingleCharacterClassSecrets(): void
    {
        self::assertSame(['mix letters with digits or symbols'], PasswordPolicy::problems('onlylettershere'));
        self::assertSame(['mix letters with digits or symbols'], PasswordPolicy::problems('1234567890123'));
    }

    public function testRejectsReusingTheUsernameOrEmail(): void
    {
        self::assertContains('do not reuse the username', PasswordPolicy::problems('administrator', 'administrator'));
        self::assertContains(
            'do not reuse the e-mail address',
            PasswordPolicy::problems('admin@example.com', 'admin', 'admin@example.com'),
        );
    }

    public function testComparesCaseInsensitively(): void
    {
        self::assertContains('do not reuse the username', PasswordPolicy::problems('Administrator', 'ADMINISTRATOR'));
    }

    public function testRejectsAbsurdlyLongPasswords(): void
    {
        self::assertSame(['use at most 200 characters'], PasswordPolicy::problems(str_repeat('a1', 101)));
    }

    public function testAssertThrowsWithEveryProblemListed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Weak password: use at least 12 characters; mix letters with digits or symbols.');

        PasswordPolicy::assert('abc');
    }

    public function testAssertReturnsThePasswordWhenItPasses(): void
    {
        self::assertSame('a-perfectly-fine-1', PasswordPolicy::assert('a-perfectly-fine-1'));
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Support\EmailValidator;
use PHPUnit\Framework\TestCase;

final class EmailValidatorTest extends TestCase
{
    public function testNormalisesAValidAddress(): void
    {
        self::assertSame('admin@example.com', EmailValidator::assert(' admin@example.com '));
        self::assertTrue(EmailValidator::isValid('ops+panel@example.co.uk'));
    }

    public function testRejectsValuesThatWouldBecomeExtraCommandArguments(): void
    {
        foreach ([
            '',
            'not an email',
            'admin@example.com --agree-tos',
            'admin@example.com;rm -rf /',
            'admin@example.com,other@example.com',
            'admin"@example.com',
            str_repeat('a', 190) . '@example.com',
        ] as $candidate) {
            self::assertFalse(EmailValidator::isValid($candidate), $candidate);
        }
    }

    public function testAssertThrowsOnAnInvalidAddress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid e-mail address');

        EmailValidator::assert('admin@');
    }
}

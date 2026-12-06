<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use InvalidArgumentException;
use OpenHosting\Auth\AccountValidator;
use PHPUnit\Framework\TestCase;

final class AccountValidatorTest extends TestCase
{
    public function testUsernameIsLowercasedAndTrimmed(): void
    {
        self::assertSame('jane.doe', AccountValidator::assertUsername('  Jane.Doe  '));
        self::assertSame('admin_2', AccountValidator::assertUsername('admin_2'));
    }

    public function testRejectsUsernamesThatWouldBreakALogLine(): void
    {
        foreach (['ab', 'has space', 'UPPER!', '../etc/passwd', "new\nline", ''] as $candidate) {
            try {
                AccountValidator::assertUsername($candidate);
                self::fail(sprintf('"%s" should have been rejected.', $candidate));
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('Invalid username', $exception->getMessage());
            }
        }
    }

    public function testEmailIsLowercased(): void
    {
        self::assertSame('jane@example.com', AccountValidator::assertEmail('Jane@Example.COM'));
    }

    public function testRejectsAnInvalidEmail(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AccountValidator::assertEmail('not-an-address');
    }

    public function testRolesAreWhitelisted(): void
    {
        self::assertSame('admin', AccountValidator::assertRole('Admin'));
        self::assertSame('site-manager', AccountValidator::assertRole('site-manager'));
        self::assertSame(['admin', 'site-manager', 'user'], AccountValidator::ROLES);
    }

    public function testRejectsAnUnknownRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown role "root"; pick one of: admin, site-manager, user.');

        AccountValidator::assertRole('root');
    }
}

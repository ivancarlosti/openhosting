<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Database\CredentialCipher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CredentialCipherTest extends TestCase
{
    public function testRoundTripsAPassword(): void
    {
        $cipher = new CredentialCipher(str_repeat('k', 32));

        $encrypted = $cipher->encrypt('S3cret-Database-Password');

        self::assertStringStartsWith('v1:', $encrypted);
        self::assertStringNotContainsString('S3cret', $encrypted);
        self::assertSame('S3cret-Database-Password', $cipher->decrypt($encrypted));
    }

    public function testUsesAFreshNonceForEveryValue(): void
    {
        $cipher = new CredentialCipher(str_repeat('k', 32));

        self::assertNotSame($cipher->encrypt('same'), $cipher->encrypt('same'));
    }

    public function testRejectsATamperedPayload(): void
    {
        $cipher = new CredentialCipher(str_repeat('k', 32));
        $encrypted = $cipher->encrypt('secret');
        $tampered = substr($encrypted, 0, -4) . 'AAAA';

        $this->expectException(RuntimeException::class);

        $cipher->decrypt($tampered);
    }

    public function testRejectsADifferentKey(): void
    {
        $encrypted = (new CredentialCipher(str_repeat('a', 32)))->encrypt('secret');

        $this->expectException(RuntimeException::class);

        (new CredentialCipher(str_repeat('b', 32)))->decrypt($encrypted);
    }

    public function testRejectsAShortAppKey(): void
    {
        $this->expectException(RuntimeException::class);

        new CredentialCipher('short');
    }
}

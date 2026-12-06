<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Auth\Totp;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testMatchesTheRfc6238VectorsForSixDigits(): void
    {
        self::assertSame('287082', Totp::code(self::RFC_SECRET, 59));
        self::assertSame('081804', Totp::code(self::RFC_SECRET, 1111111109));
        self::assertSame('050471', Totp::code(self::RFC_SECRET, 1111111111));
        self::assertSame('005924', Totp::code(self::RFC_SECRET, 1234567890));
        self::assertSame('279037', Totp::code(self::RFC_SECRET, 2000000000));
    }

    public function testVerifiesTheCurrentCodeAndTheAdjacentWindow(): void
    {
        $now = 1_700_000_000;
        $code = Totp::code(self::RFC_SECRET, $now);

        self::assertTrue(Totp::verify(self::RFC_SECRET, $code, $now));
        self::assertTrue(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $now - 30), $now));
        self::assertTrue(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $now + 30), $now));
        self::assertFalse(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $now + 90), $now));
        self::assertFalse(Totp::verify(self::RFC_SECRET, '12345', $now));
    }

    public function testGeneratesABase32SecretAndAnOtpauthUri(): void
    {
        $secret = Totp::generateSecret();

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        self::assertNotSame($secret, Totp::generateSecret());
        self::assertSame($secret, Totp::base32Encode(Totp::base32Decode($secret)));
        self::assertStringContainsString('otpauth://totp/OpenHosting:admin', Totp::uri($secret, 'admin'));
        self::assertStringContainsString('secret=' . $secret, Totp::uri($secret, 'admin'));
    }
}

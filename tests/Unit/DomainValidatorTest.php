<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use InvalidArgumentException;
use OpenHosting\Support\DomainValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DomainValidatorTest extends TestCase
{
    #[DataProvider('validDomains')]
    public function testAcceptsValidDomains(string $domain): void
    {
        self::assertTrue(DomainValidator::isValidDomain($domain), $domain);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validDomains(): iterable
    {
        yield 'simple' => ['example.com'];
        yield 'subdomain' => ['panel.example.com'];
        yield 'country code' => ['example.co.uk'];
        yield 'punycode' => ['xn--bcher-kva.example'];
        yield 'hyphenated' => ['my-site.example.com'];
        yield 'numeric label' => ['s3.example.com'];
    }

    #[DataProvider('invalidDomains')]
    public function testRejectsInvalidDomains(string $domain): void
    {
        self::assertFalse(DomainValidator::isValidDomain($domain), $domain);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDomains(): iterable
    {
        yield 'empty' => [''];
        yield 'single label' => ['localhost'];
        yield 'space' => ['exa mple.com'];
        yield 'underscore' => ['bad_domain.com'];
        yield 'leading hyphen' => ['-bad.example.com'];
        yield 'trailing hyphen' => ['bad-.example.com'];
        yield 'ipv4' => ['192.0.2.10'];
        yield 'label too long' => [str_repeat('a', 64) . '.com'];
        yield 'trailing dot only' => ['.'];
        yield 'shell metacharacters' => ['example.com;rm -rf /'];
    }

    public function testAssertDomainNormalisesCaseAndWhitespace(): void
    {
        self::assertSame('example.com', DomainValidator::assertDomain('  EXAMPLE.com '));
    }

    public function testAssertDomainThrowsForInvalidInput(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DomainValidator::assertDomain('not a domain');
    }

    public function testDerivesSiteUserFromDomain(): void
    {
        self::assertSame('example-com', DomainValidator::siteUserFromDomain('example.com'));
        self::assertSame('panel-example-com', DomainValidator::siteUserFromDomain('panel.example.com'));
    }

    public function testSiteUsersRejectReservedAndInvalidNames(): void
    {
        self::assertTrue(DomainValidator::isValidSiteUser('acme'));
        self::assertTrue(DomainValidator::isValidSiteUser('acme-com'));

        self::assertFalse(DomainValidator::isValidSiteUser('root'));
        self::assertFalse(DomainValidator::isValidSiteUser('openhosting'));
        self::assertFalse(DomainValidator::isValidSiteUser('ab'));
        self::assertFalse(DomainValidator::isValidSiteUser('Acme'));
        self::assertFalse(DomainValidator::isValidSiteUser('-acme'));
        self::assertFalse(DomainValidator::isValidSiteUser('acme-'));
        self::assertFalse(DomainValidator::isValidSiteUser('acme;id'));
        self::assertFalse(DomainValidator::isValidSiteUser(str_repeat('a', 33)));
    }

    public function testDatabaseNamesAreRestrictedToSafeIdentifiers(): void
    {
        self::assertTrue(DomainValidator::isValidDatabaseName('acme_db'));
        self::assertTrue(DomainValidator::isValidDatabaseName('DB1'));

        self::assertFalse(DomainValidator::isValidDatabaseName('acme-db'));
        self::assertFalse(DomainValidator::isValidDatabaseName('acme db'));
        self::assertFalse(DomainValidator::isValidDatabaseName('` DROP DATABASE mysql`'));
        self::assertFalse(DomainValidator::isValidDatabaseName(str_repeat('a', 65)));
    }

    public function testPhpVersionsStartAt82AndInclude86(): void
    {
        self::assertTrue(DomainValidator::isValidPhpVersion('8.2'));
        self::assertTrue(DomainValidator::isValidPhpVersion('8.5'));
        self::assertTrue(DomainValidator::isValidPhpVersion('8.6'));
        self::assertSame('8.6', DomainValidator::DEFAULT_PHP);

        self::assertFalse(DomainValidator::isValidPhpVersion('8.1'));
        self::assertFalse(DomainValidator::isValidPhpVersion('7.4'));
        self::assertFalse(DomainValidator::isValidPhpVersion('8.7'));
    }

    public function testAssertPhpVersionThrowsForUnsupportedVersions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DomainValidator::assertPhpVersion('7.4');
    }

    public function testSiteUserPasswordsMustBeLongAndMixedAndSurviveChpasswd(): void
    {
        self::assertSame(
            'correct horse battery 42',
            DomainValidator::assertSiteUserPassword('correct horse battery 42', 'example-com'),
        );

        self::assertFalse(self::passwordAccepted('too-short1'));
        self::assertFalse(self::passwordAccepted('onlylettersandnothingelse'));
        self::assertFalse(self::passwordAccepted('1234567890123'));
        self::assertFalse(self::passwordAccepted("with\nnewline-and-digits"));
        self::assertFalse(self::passwordAccepted('with:colon-and-digits'));
        self::assertFalse(self::passwordAccepted('example-com-password1', 'example-com'));
    }

    public function testRootDirectoriesAreASinglePathSegment(): void
    {
        self::assertTrue(DomainValidator::isValidRootDirectory('public'));
        self::assertTrue(DomainValidator::isValidRootDirectory('web.root-2'));
        self::assertSame('public', DomainValidator::assertRootDirectory('/public/'));

        self::assertFalse(DomainValidator::isValidRootDirectory('..'));
        self::assertFalse(DomainValidator::isValidRootDirectory('.'));
        self::assertFalse(DomainValidator::isValidRootDirectory('../public'));
        self::assertFalse(DomainValidator::isValidRootDirectory('public/../etc'));
        self::assertFalse(DomainValidator::isValidRootDirectory('-public'));
    }

    private static function passwordAccepted(string $password, ?string $siteUser = null): bool
    {
        try {
            DomainValidator::assertSiteUserPassword($password, $siteUser);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use InvalidArgumentException;
use OpenHosting\Support\DomainValidator;
use RuntimeException;

/**
 * Generated site-user passwords.
 *
 * The panel has no JavaScript (CSP `default-src 'none'`), so the "generate"
 * button of CloudPanel becomes a value the server renders into the form. The
 * alphabet leaves out `0/O`, `1/l/I` because the password is read off the
 * screen and typed once into an SFTP client, and `chpasswd` never sees a colon.
 *
 * What is generated here still has to pass `DomainValidator::assertSiteUserPassword()`,
 * the same check the CLI applies, so the panel cannot propose something
 * `site:add:php` would reject.
 */
final class SitePassword
{
    public const LENGTH = 20;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    public static function generate(int $length = self::LENGTH): string
    {
        $length = max(DomainValidator::MIN_PASSWORD_LENGTH, min(128, $length));
        $maximum = strlen(self::ALPHABET) - 1;
        $password = '';

        for ($index = 0; $index < $length; $index++) {
            $password .= self::ALPHABET[random_int(0, $maximum)];
        }

        return $password;
    }

    /**
     * A password that also survives `assertSiteUserPassword()` for this account.
     *
     * The only realistic rejection is an accidentally embedded site user name,
     * which the length makes improbable but not impossible; retrying is cheaper
     * than explaining that to an operator.
     */
    public static function suggest(string $siteUser = ''): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $password = self::generate();

            try {
                return DomainValidator::assertSiteUserPassword($password, $siteUser);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        throw new RuntimeException('Unable to generate a site-user password; type one instead.');
    }
}

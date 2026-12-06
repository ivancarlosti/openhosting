<?php

declare(strict_types=1);

namespace OpenHosting\Certificate;

use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\EmailValidator;
use OpenHosting\System\CommandResult;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use RuntimeException;

/**
 * Let's Encrypt client. OpenHosting uses certbot with the webroot plugin because
 * it needs nothing but plain HTTP on port 80: no nginx plugin, no downtime and
 * no control over the panel's nginx configuration.
 *
 * The deploy hook points back at "ohctl panel:domain:sync-certificate", so a
 * renewal copies the new files into the certificate store and reloads nginx.
 * Without it nginx would keep serving the expired certificate.
 */
final class AcmeClient
{
    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly CertificateStore $certificates = new CertificateStore(),
        private readonly string $liveDirectory = '/etc/letsencrypt/live',
        private readonly string $ohctl = '/usr/local/bin/ohctl',
        private readonly string $certbot = '/usr/bin/certbot',
        private readonly string $aptGet = '/usr/bin/apt-get',
    ) {
    }

    public function isInstalled(): bool
    {
        return is_executable($this->certbot);
    }

    public function installPackage(): CommandResult
    {
        $update = $this->runner->run([$this->aptGet, 'update']);

        if (!$update->successful()) {
            return $update;
        }

        return $this->runner->run([$this->aptGet, 'install', '-y', 'certbot']);
    }

    /**
     * Request (or renew) a certificate. Renewal is idempotent: certbot keeps an
     * existing, still valid certificate unless --force-renewal is passed.
     *
     * `$deployHook` is the command certbot runs after issuance/renewal. The
     * dashboard uses its own panel command; a site passes
     * `site:ssl:sync-certificate`, so renewal re-installs the right lineage.
     */
    public function issue(string $domain, ?string $email = null, ?string $deployHook = null): CommandResult
    {
        $domain = DomainValidator::assertDomain($domain);

        $command = [
            $this->certbot, 'certonly',
            '--webroot', '--webroot-path', $this->certificates->acmeWebroot(),
            '--domain', $domain,
            '--cert-name', $domain,
            '--non-interactive',
            '--agree-tos',
            '--deploy-hook', $deployHook ?? $this->deployHook($domain),
        ];

        if ($email === null || $email === '') {
            // Mirrors the CloudPanel script: an explicit --email is better
            // (expiry warnings), but a missing address must not block setup.
            $command[] = '--register-unsafely-without-email';
        } else {
            $command[] = '--email';
            $command[] = EmailValidator::assert($email);
        }

        return $this->runner->run($command);
    }

    public function deployHook(string $domain): string
    {
        return sprintf('%s panel:domain:sync-certificate --domain=%s', $this->ohctl, DomainValidator::assertDomain($domain));
    }

    public function livePath(string $domain): string
    {
        return sprintf('%s/%s', $this->liveDirectory, DomainValidator::assertDomain($domain));
    }

    /**
     * Read the lineage certbot just wrote. Full chain first: nginx wants the
     * intermediate certificates in the same file.
     *
     * @return array{certificate: string, key: string}
     */
    public function readCertificate(string $domain): array
    {
        $directory = $this->livePath($domain);
        $certificateFile = $directory . '/fullchain.pem';
        $keyFile = $directory . '/privkey.pem';

        if (!is_readable($certificateFile) || !is_readable($keyFile)) {
            throw new RuntimeException(sprintf(
                'certbot did not create %s/{fullchain,privkey}.pem; check the certificate request output.',
                $directory,
            ));
        }

        $certificate = file_get_contents($certificateFile);
        $key = file_get_contents($keyFile);

        if ($certificate === false || $key === false) {
            throw new RuntimeException(sprintf('Unable to read the certificate for "%s".', $domain));
        }

        return ['certificate' => $certificate, 'key' => $key];
    }
}

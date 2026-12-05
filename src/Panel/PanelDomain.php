<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use OpenHosting\Certificate\AcmeClient;
use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Throwable;

/**
 * Moves the dashboard from https://<hostname>:8443 to https://<domain>: writes
 * the vhost, proves nginx accepted it, issues a Let's Encrypt certificate and
 * re-renders the vhost so HTTP/3 can be advertised.
 *
 * Ordering matters: the vhost must be live before certbot runs (HTTP-01 needs
 * port 80), and a rejected vhost must never be left in sites-enabled, so every
 * write is followed by "nginx -t" and rolled back on failure.
 */
final class PanelDomain
{
    public function __construct(
        private readonly Nginx $nginx,
        private readonly CertificateStore $certificates,
        private readonly AcmeClient $acme,
        private readonly VhostRenderer $renderer,
        private readonly string $vhostDirectory = '/etc/nginx/sites-available',
        private readonly string $enabledDirectory = '/etc/nginx/sites-enabled',
        private readonly string $panelRoot = '/opt/openhosting/current/public',
        private readonly string $phpSocket = 'unix:/run/php/openhosting.sock',
        private readonly string $logDirectory = '/var/log/openhosting',
    ) {
    }

    /**
     * @param callable(string): void $log
     */
    public function apply(string $domain, ?string $email, bool $requestCertificate, callable $log): PanelDomainStatus
    {
        $domain = DomainValidator::assertDomain($domain);

        if (!$this->nginx->isInstalled()) {
            throw new RuntimeException('nginx is not installed; run the OpenHosting installer first.');
        }

        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);

        $previousVhost = is_file($vhostPath) ? (string) file_get_contents($vhostPath) : null;
        $previousLink = is_link($enabledPath) ? (string) readlink($enabledPath) : null;

        $this->certificates->ensureDirectories();

        if (!$this->certificates->has($domain)) {
            $log(sprintf('No certificate for %s yet; writing a 1-day self-signed placeholder so nginx can load the vhost.', $domain));
            $this->certificates->createSelfSigned($domain);
        }

        try {
            $this->publish($domain, $vhostPath, $enabledPath, $log);
        } catch (Throwable $exception) {
            $this->restore($vhostPath, $enabledPath, $previousVhost, $previousLink);
            $log('The previous nginx configuration was restored.');

            throw $exception;
        }

        if ($requestCertificate && !$this->certificates->isTrusted($domain)) {
            $this->requestCertificate($domain, $email, $log);
        }

        return $this->status($domain);
    }

    /**
     * certbot deploy hook entry point: copy the renewed lineage into the
     * certificate store, re-render the vhost (Alt-Svc/HSTS need a trusted
     * certificate) and reload nginx.
     *
     * @param callable(string): void $log
     */
    public function syncCertificate(string $domain, callable $log): PanelDomainStatus
    {
        $domain = DomainValidator::assertDomain($domain);
        $this->installCertificate($domain, $log);

        $vhostPath = $this->vhostPath($domain);

        if (is_file($vhostPath)) {
            $this->writeVhost($domain, $vhostPath, $this->nginx->hasHttp3Support());
            $this->reloadOrFail();
        }

        return $this->status($domain);
    }

    public function remove(string $domain): PanelDomainStatus
    {
        $domain = DomainValidator::assertDomain($domain);

        foreach ([$this->enabledPath($domain), $this->vhostPath($domain)] as $path) {
            if (!is_link($path) && !is_file($path)) {
                continue;
            }

            if (!unlink($path)) {
                throw new RuntimeException(sprintf('Unable to remove "%s".', $path));
            }
        }

        if ($this->nginx->isInstalled()) {
            $this->reloadOrFail();
        }

        return $this->status($domain);
    }

    public function status(string $domain): PanelDomainStatus
    {
        $domain = DomainValidator::assertDomain($domain);
        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);
        $certificate = $this->certificates->inspect($domain);

        return new PanelDomainStatus(
            domain: $domain,
            vhostPath: $vhostPath,
            vhostPresent: is_file($vhostPath),
            vhostEnabled: is_link($enabledPath) && readlink($enabledPath) === $vhostPath,
            loaded: $this->nginx->isServerNameLoaded($domain),
            certificateType: $certificate === null ? null : ($certificate['trusted'] ? 'letsencrypt' : 'self-signed'),
            issuer: $certificate['issuer'] ?? null,
            notAfter: $certificate['not_after'] ?? null,
            enabledDirectory: $this->enabledDirectory,
        );
    }

    private function publish(string $domain, string $vhostPath, string $enabledPath, callable $log): void
    {
        $http3 = $this->nginx->hasHttp3Support();

        $this->writeVhost($domain, $vhostPath, $http3);
        $this->enable($vhostPath, $enabledPath);

        $test = $this->nginx->test();

        if (!$test->successful() && $http3) {
            // "nginx -V" lists --with-http_v3_module even when it is a dynamic
            // module that is not loaded, so retry once without QUIC.
            $log('nginx rejected the HTTP/3 vhost; retrying with plain TLS listeners.');
            $this->writeVhost($domain, $vhostPath, false);
            $test = $this->nginx->test();
        }

        if (!$test->successful()) {
            throw new RuntimeException(sprintf('nginx rejected the dashboard vhost (%s).', $test->describe()));
        }

        $this->reloadOrFail();

        if (!$this->nginx->isServerNameLoaded($domain)) {
            $log(sprintf(
                'Warning: "nginx -T" does not list %s; check that nginx.conf includes %s/*.conf.',
                $domain,
                $this->enabledDirectory,
            ));
        }

        $log(sprintf('Dashboard vhost written: %s', $vhostPath));
    }

    /**
     * @param callable(string): void $log
     */
    private function requestCertificate(string $domain, ?string $email, callable $log): void
    {
        if (!$this->acme->isInstalled()) {
            $log('certbot is not installed; installing it with apt-get.');

            $install = $this->acme->installPackage();

            if (!$install->successful()) {
                throw new RuntimeException(sprintf('Unable to install certbot (%s).', $install->describe()));
            }
        }

        $log(sprintf(
            'Requesting a Let\'s Encrypt certificate for %s (HTTP-01 from %s).',
            $domain,
            $this->certificates->acmeWebroot(),
        ));

        $result = $this->acme->issue($domain, $email);

        if (!$result->successful()) {
            throw new RuntimeException(sprintf(
                'Let\'s Encrypt did not issue a certificate for "%s" (%s). The dashboard still works over HTTPS with the self-signed placeholder; point DNS at this server, keep port 80 open and re-run.',
                $domain,
                $result->describe(),
            ));
        }

        $this->installCertificate($domain, $log);

        $vhostPath = $this->vhostPath($domain);

        if (is_file($vhostPath)) {
            $this->writeVhost($domain, $vhostPath, $this->nginx->hasHttp3Support());
            $this->reloadOrFail();
        }
    }

    /**
     * @param callable(string): void $log
     */
    private function installCertificate(string $domain, callable $log): void
    {
        $material = $this->acme->readCertificate($domain);

        $this->certificates->install($domain, $material['certificate'], $material['key']);

        $log(sprintf(
            'Certificate installed: %s (key %s, mode 0600)',
            $this->certificates->certificatePath($domain),
            $this->certificates->keyPath($domain),
        ));
    }

    private function writeVhost(string $domain, string $path, bool $http3): void
    {
        $contents = $this->renderer->renderPanelDomain([
            'domain' => $domain,
            'panelRoot' => $this->panelRoot,
            'phpSocket' => $this->phpSocket,
            'acmeWebroot' => $this->certificates->acmeWebroot(),
            'certificate' => $this->certificates->certificatePath($domain),
            'certificateKey' => $this->certificates->keyPath($domain),
            'logDirectory' => $this->logDirectory,
            'http3' => $http3,
            'trustedCertificate' => $this->certificates->isTrusted($domain),
        ]);

        $this->ensureDirectory($this->vhostDirectory);

        $temporary = $path . '.tmp';

        if (@file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, 0644);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }
    }

    private function enable(string $vhostPath, string $enabledPath): void
    {
        $this->ensureDirectory($this->enabledDirectory);

        if (is_link($enabledPath) && readlink($enabledPath) === $vhostPath) {
            return;
        }

        if (is_link($enabledPath) || is_file($enabledPath)) {
            unlink($enabledPath);
        }

        if (!symlink($vhostPath, $enabledPath)) {
            throw new RuntimeException(sprintf('Unable to enable "%s".', $enabledPath));
        }
    }

    private function reloadOrFail(): void
    {
        $reload = $this->nginx->reload();

        if (!$reload->successful()) {
            throw new RuntimeException(sprintf('Unable to reload nginx (%s).', $reload->describe()));
        }
    }

    private function restore(string $vhostPath, string $enabledPath, ?string $previousVhost, ?string $previousLink): void
    {
        if ($previousVhost === null) {
            @unlink($vhostPath);
        } else {
            @file_put_contents($vhostPath, $previousVhost);
            @chmod($vhostPath, 0644);
        }

        if (is_link($enabledPath)) {
            @unlink($enabledPath);
        }

        if ($previousLink !== null && !is_link($enabledPath)) {
            @symlink($previousLink, $enabledPath);
        }

        // Best effort: get nginx back to the configuration it had before.
        if ($this->nginx->test()->successful()) {
            $this->nginx->reload();
        }
    }

    private function ensureDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (!@mkdir($path, 0755, true) && !is_dir($path)) {
            throw new RuntimeException(sprintf('Unable to create directory "%s".', $path));
        }
    }

    private function vhostPath(string $domain): string
    {
        return sprintf('%s/%s.conf', $this->vhostDirectory, $domain);
    }

    private function enabledPath(string $domain): string
    {
        return sprintf('%s/%s.conf', $this->enabledDirectory, $domain);
    }
}

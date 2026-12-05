<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Throwable;

/**
 * Adds one PHP site: a Linux user (CloudPanel model), its home skeleton, its own
 * PHP-FPM pool bound to that user and a vhost that proxies to that pool.
 *
 * Ordering is the whole point. The account and the document root exist before
 * nginx is asked to serve them, because nginx refuses to start when the access
 * log directory is missing; and every activation (`php-fpm -t`, `nginx -t`) is
 * followed by a reload, so a rejected configuration is undone instead of left
 * behind on disk.
 */
final class SiteProvisioner
{
    public function __construct(
        private readonly Nginx $nginx,
        private readonly VhostRenderer $renderer,
        private readonly LinuxUser $users,
        private readonly PhpFpm $fpm,
        private readonly CertificateStore $certificates,
        private readonly string $vhostDirectory = '/etc/nginx/sites-available',
        private readonly string $enabledDirectory = Nginx::SITES_ENABLED_DIRECTORY,
    ) {
    }

    /**
     * @param array{
     *     domain: string,
     *     siteUser: string,
     *     phpVersion: string,
     *     phpFpmPort: int,
     *     rootDirectory: string,
     *     http3: bool,
     *     password: string|null,
     *     sshKeys: list<string>
     * } $site
     * @param callable(string): void $log
     */
    public function apply(array $site, callable $log): SiteStatus
    {
        $domain = DomainValidator::assertDomain($site['domain']);
        $siteUser = DomainValidator::assertSiteUser($site['siteUser']);
        $phpVersion = DomainValidator::assertPhpVersion($site['phpVersion']);
        $rootDirectory = DomainValidator::assertRootDirectory($site['rootDirectory']);
        $port = $site['phpFpmPort'];
        $http3 = $site['http3'];

        if (!$this->nginx->isInstalled()) {
            throw new RuntimeException('nginx is not installed; run the OpenHosting installer first.');
        }

        if (!$this->fpm->isInstalled($phpVersion)) {
            throw new RuntimeException(sprintf(
                'php%s-fpm is not installed; install the php%s-fpm package before adding a PHP %s site.',
                $phpVersion,
                $phpVersion,
                $phpVersion,
            ));
        }

        $this->users->assertUsable($siteUser);

        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);
        $previousVhost = is_file($vhostPath) ? (string) file_get_contents($vhostPath) : null;
        $previousLink = is_link($enabledPath) ? (string) readlink($enabledPath) : null;

        $userCreated = $this->users->create($siteUser, $site['password'], $site['sshKeys'], $log);
        $home = $this->users->homeDirectory($siteUser);
        $documentRoot = $this->users->createSkeleton($siteUser, $domain, $rootDirectory);

        $log(sprintf('Document root: %s', $documentRoot));

        try {
            $poolPath = $this->fpm->write($phpVersion, $domain, $siteUser, $documentRoot, $home, $port);
            $log(sprintf('PHP %s pool running as "%s" on 127.0.0.1:%d: %s', $phpVersion, $siteUser, $port, $poolPath));

            $this->publish($domain, $siteUser, $vhostPath, $enabledPath, $documentRoot, $phpVersion, $rootDirectory, $port, $http3, $log);
        } catch (Throwable $exception) {
            $this->rollback($phpVersion, $domain, $siteUser, $vhostPath, $enabledPath, $previousVhost, $previousLink, $userCreated, $log);

            throw $exception;
        }

        return new SiteStatus(
            domain: $domain,
            siteUser: $siteUser,
            userCreated: $userCreated,
            documentRoot: $documentRoot,
            phpVersion: $phpVersion,
            phpFpmPort: $port,
            poolPath: $poolPath,
            vhostPath: $vhostPath,
            vhostEnabled: is_link($enabledPath) && readlink($enabledPath) === $vhostPath,
            loaded: $this->nginx->isServerNameLoaded($domain),
            enabledDirectory: $this->enabledDirectory,
        );
    }

    /**
     * @param callable(string): void $log
     */
    private function publish(
        string $domain,
        string $siteUser,
        string $vhostPath,
        string $enabledPath,
        string $documentRoot,
        string $phpVersion,
        string $rootDirectory,
        int $port,
        bool $http3,
        callable $log,
    ): void {
        $this->certificates->ensureDirectories();

        if (!$this->certificates->has($domain)) {
            $log(sprintf('No certificate for %s yet; writing a 1-day self-signed placeholder so nginx can load the vhost.', $domain));
            $this->certificates->createSelfSigned($domain);
        }

        $this->writeVhost($domain, $siteUser, $vhostPath, $documentRoot, $phpVersion, $rootDirectory, $port, $http3);
        $this->enable($vhostPath, $enabledPath);

        $test = $this->nginx->test();

        if (!$test->successful() && $http3) {
            // "nginx -V" lists --with-http_v3_module even when it is a dynamic
            // module that is not loaded, so retry once without QUIC.
            $log('nginx rejected the HTTP/3 vhost; retrying with plain TLS listeners.');
            $this->writeVhost($domain, $siteUser, $vhostPath, $documentRoot, $phpVersion, $rootDirectory, $port, false);
            $test = $this->nginx->test();
        }

        if (!$test->successful()) {
            throw new RuntimeException(sprintf('nginx rejected the vhost for %s (%s).', $domain, $test->describe()));
        }

        $reload = $this->nginx->reload();

        if (!$reload->successful()) {
            throw new RuntimeException(sprintf('Unable to reload nginx (%s).', $reload->describe()));
        }

        if (!$this->nginx->isServerNameLoaded($domain)) {
            $log(sprintf(
                'Warning: "nginx -T" does not list %s; check that nginx.conf includes %s/*.conf.',
                $domain,
                $this->enabledDirectory,
            ));
        }

        $log(sprintf('Site vhost written: %s', $vhostPath));
    }

    private function writeVhost(
        string $domain,
        string $siteUser,
        string $path,
        string $documentRoot,
        string $phpVersion,
        string $rootDirectory,
        int $port,
        bool $http3,
    ): void {
        $contents = $this->renderer->renderPhpSite([
            'domain' => $domain,
            'siteUser' => $siteUser,
            'root' => $documentRoot,
            'phpVersion' => $phpVersion,
            'phpFpmPort' => $port,
            'rootDirectory' => $rootDirectory,
            'http3' => $http3,
            // Advertising HTTP/3 with the self-signed placeholder makes browsers
            // try QUIC and fail, so Alt-Svc waits for a trusted certificate.
            'altSvc' => $http3 && $this->certificates->isTrusted($domain),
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

    /**
     * @param callable(string): void $log
     */
    private function rollback(
        string $phpVersion,
        string $domain,
        string $siteUser,
        string $vhostPath,
        string $enabledPath,
        ?string $previousVhost,
        ?string $previousLink,
        bool $userCreated,
        callable $log,
    ): void {
        $this->fpm->remove($phpVersion, $domain);
        $this->restore($vhostPath, $enabledPath, $previousVhost, $previousLink);
        $log('Rolled the PHP-FPM pool and the vhost back.');

        if ($userCreated) {
            // Deleting a freshly created account would also delete its home,
            // and a re-run reuses it; leaving it in place is the safe default.
            $log(sprintf('The site user "%s" was created and left in place; fix the error and re-run.', $siteUser));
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
        return sprintf('%s/%s.conf', $this->vhostDirectory, DomainValidator::assertDomain($domain));
    }

    private function enabledPath(string $domain): string
    {
        return sprintf('%s/%s.conf', $this->enabledDirectory, DomainValidator::assertDomain($domain));
    }
}

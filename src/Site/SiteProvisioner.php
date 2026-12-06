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
     * Change the PHP version, the document root or the HTTP/3 setting of an
     * existing site.
     *
     * The account, the home skeleton and the loopback port stay as they are:
     * only the pool and the vhost are rewritten. The previous pool *contents* are
     * captured first, because a pool that php-fpm rejects would otherwise leave
     * the site without PHP on both the old and the new version.
     *
     * @param array{
     *     domain: string,
     *     siteUser: string,
     *     phpVersion: string,
     *     phpFpmPort: int,
     *     rootDirectory: string,
     *     http3: bool,
     *     previousPhpVersion: string
     * } $site
     * @param callable(string): void $log
     */
    public function change(array $site, callable $log): SiteStatus
    {
        $domain = DomainValidator::assertDomain($site['domain']);
        $siteUser = DomainValidator::assertSiteUser($site['siteUser']);
        $phpVersion = DomainValidator::assertPhpVersion($site['phpVersion']);
        $previousPhpVersion = DomainValidator::assertPhpVersion($site['previousPhpVersion']);
        $rootDirectory = DomainValidator::assertRootDirectory($site['rootDirectory']);
        $port = $site['phpFpmPort'];
        $http3 = $site['http3'];

        if (!$this->nginx->isInstalled()) {
            throw new RuntimeException('nginx is not installed; run the OpenHosting installer first.');
        }

        if (!$this->fpm->isInstalled($phpVersion)) {
            throw new RuntimeException(sprintf(
                'php%s-fpm is not installed; install the php%s-fpm package before switching %s to PHP %s.',
                $phpVersion,
                $phpVersion,
                $domain,
                $phpVersion,
            ));
        }

        $this->users->assertUsable($siteUser);

        $home = $this->users->homeDirectory($siteUser);
        $documentRoot = $this->users->ensureDocumentRoot($siteUser, $domain, $rootDirectory);
        $log(sprintf('Document root: %s', $documentRoot));

        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);
        $previousVhost = is_file($vhostPath) ? (string) file_get_contents($vhostPath) : null;
        $previousLink = is_link($enabledPath) ? (string) readlink($enabledPath) : null;
        $previousPool = $this->poolContents($previousPhpVersion, $domain);

        try {
            $poolPath = $this->fpm->write($phpVersion, $domain, $siteUser, $documentRoot, $home, $port);
            $log(sprintf('PHP %s pool running as "%s" on 127.0.0.1:%d: %s', $phpVersion, $siteUser, $port, $poolPath));

            $this->publish($domain, $siteUser, $vhostPath, $enabledPath, $documentRoot, $phpVersion, $rootDirectory, $port, $http3, $log);

            if ($phpVersion !== $previousPhpVersion) {
                // Only once the new vhost is served: a failure above must leave
                // the site running on the PHP version it had.
                $this->fpm->remove($previousPhpVersion, $domain);
                $log(sprintf('Removed the PHP %s pool of %s.', $previousPhpVersion, $domain));
            }
        } catch (Throwable $exception) {
            $this->restorePool($phpVersion, $domain, $previousPool);
            $this->restore($vhostPath, $enabledPath, $previousVhost, $previousLink);
            $log('Rolled the PHP-FPM pool and the vhost back.');

            throw $exception;
        }

        return new SiteStatus(
            domain: $domain,
            siteUser: $siteUser,
            userCreated: false,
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
     * Stop serving a site by removing it from the enabled directory, keeping the
     * vhost file so `resume()` has something to enable again.
     *
     * The order matters: nginx is tested before the reload, so a suspension that
     * would break the tree is undone by putting the symlink back.
     *
     * @param callable(string): void $log
     */
    public function suspend(string $domain, callable $log): void
    {
        $domain = DomainValidator::assertDomain($domain);

        if (!$this->nginx->isInstalled()) {
            throw new RuntimeException('nginx is not installed; run the OpenHosting installer first.');
        }

        $enabledPath = $this->enabledPath($domain);

        if (!is_link($enabledPath) && !is_file($enabledPath)) {
            $log(sprintf('The vhost of %s is not enabled; it is already suspended.', $domain));

            return;
        }

        if (!is_link($enabledPath)) {
            // The enabled directory is read directly by some layouts; there the
            // "link" *is* the configuration, and deleting it would delete the
            // site. Refuse instead of guessing.
            throw new RuntimeException(sprintf(
                'The vhost of %s is a regular file in %s, not a symlink to %s; move it and enable it with a symlink before suspending it.',
                $domain,
                $this->enabledDirectory,
                $this->vhostDirectory,
            ));
        }

        $target = (string) readlink($enabledPath);
        @unlink($enabledPath);

        $this->reloadOrRestoreLink($domain, $target, $enabledPath);

        $log(sprintf('Suspended %s: the vhost is disabled but kept in %s.', $domain, $this->vhostPath($domain)));
    }

    /**
     * Enable the vhost of a suspended site again.
     *
     * @param callable(string): void $log
     */
    public function resume(string $domain, callable $log): void
    {
        $domain = DomainValidator::assertDomain($domain);

        if (!$this->nginx->isInstalled()) {
            throw new RuntimeException('nginx is not installed; run the OpenHosting installer first.');
        }

        $vhostPath = $this->vhostPath($domain);

        if (!is_file($vhostPath)) {
            throw new RuntimeException(sprintf(
                'There is no vhost for %s in %s; add the site with "ohctl site:add:php" instead of resuming it.',
                $domain,
                $this->vhostDirectory,
            ));
        }

        $this->enable($vhostPath, $this->enabledPath($domain));

        $test = $this->nginx->test();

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

        $log(sprintf('Resumed %s from %s.', $domain, $vhostPath));
    }

    /**
     * Remove the vhost and the pool of one site.
     *
     * The account is only deleted on request, and only when nothing else needs
     * it: a reused site user often still serves other domains. Files are removed
     * before the reload so nginx never points at a document root that is gone.
     *
     * @param callable(string): void $log
     */
    public function remove(
        string $domain,
        string $phpVersion,
        string $siteUser,
        bool $deleteSiteUser,
        callable $log,
    ): void {
        $domain = DomainValidator::assertDomain($domain);
        $phpVersion = DomainValidator::assertPhpVersion($phpVersion);
        $siteUser = DomainValidator::assertSiteUser($siteUser);

        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);

        if (is_link($enabledPath) || is_file($enabledPath)) {
            @unlink($enabledPath);
        }

        if (is_file($vhostPath)) {
            @unlink($vhostPath);
        }

        $this->fpm->remove($phpVersion, $domain);
        $log(sprintf('Removed the vhost %s and the PHP %s pool.', $vhostPath, $phpVersion));

        if ($this->nginx->isInstalled()) {
            $test = $this->nginx->test();

            if (!$test->successful()) {
                throw new RuntimeException(sprintf(
                    'The files of %s are removed, but nginx rejects the configuration without them (%s); it still serves the previous configuration.',
                    $domain,
                    $test->describe(),
                ));
            }

            $reload = $this->nginx->reload();

            if (!$reload->successful()) {
                throw new RuntimeException(sprintf('Unable to reload nginx (%s).', $reload->describe()));
            }
        }

        if ($deleteSiteUser) {
            $this->users->remove($siteUser, true, $log);
        }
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

    /**
     * Validate and reload nginx after the enabled symlink was removed; put the
     * link back when either step fails, so a refused suspension changes nothing.
     */
    private function reloadOrRestoreLink(string $domain, string $target, string $enabledPath): void
    {
        $test = $this->nginx->test();

        if (!$test->successful()) {
            @symlink($target, $enabledPath);

            throw new RuntimeException(sprintf(
                'nginx rejects the configuration without %s (%s); the vhost was enabled again, so the site could not be suspended.',
                $domain,
                $test->describe(),
            ));
        }

        $reload = $this->nginx->reload();

        if (!$reload->successful()) {
            @symlink($target, $enabledPath);

            throw new RuntimeException(sprintf(
                'Unable to reload nginx (%s); the vhost of %s was enabled again.',
                $reload->describe(),
                $domain,
            ));
        }
    }

    /**
     * Current contents of a pool file, or null when there is none yet.
     */
    private function poolContents(string $version, string $domain): ?string
    {
        $path = $this->fpm->poolPath($version, $domain);

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /**
     * Put the pool of `$version` back the way it was, for a change that failed
     * after php-fpm had already accepted the rewritten pool.
     */
    private function restorePool(string $version, string $domain, ?string $previousContents): void
    {
        $path = $this->fpm->poolPath($version, $domain);

        if ($previousContents === null) {
            if (is_file($path)) {
                @unlink($path);
            }
        } elseif (@file_put_contents($path, $previousContents) !== false) {
            @chmod($path, 0644);
        }

        if (!$this->fpm->isInstalled($version) || !$this->fpm->test($version)->successful()) {
            return;
        }

        try {
            $this->fpm->reload($version);
        } catch (RuntimeException) {
            // Best effort: the caller is already reporting the original failure,
            // and a manual `systemctl reload php<version>-fpm` fixes this.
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

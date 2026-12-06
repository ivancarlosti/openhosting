<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\Template;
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
        private readonly SystemdUnit $systemd = new SystemdUnit(),
        private readonly string $vhostDirectory = '/etc/nginx/sites-available',
        private readonly string $enabledDirectory = Nginx::SITES_ENABLED_DIRECTORY,
    ) {
    }

    /**
     * @param array{
     *     domain: string,
     *     siteUser: string,
     *     siteType?: string,
     *     phpVersion?: string,
     *     phpFpmPort?: int,
     *     rootDirectory: string,
     *     http3: bool,
     *     password: string|null,
     *     sshKeys: list<string>,
     *     appPort?: int,
     *     appCommand?: string,
     *     reverseProxyUrl?: string
     * } $site
     * @param callable(string): void $log
     */
    public function apply(array $site, callable $log): SiteStatus
    {
        $domain = DomainValidator::assertDomain($site['domain']);
        $siteUser = DomainValidator::assertSiteUser($site['siteUser']);
        $siteType = SiteType::assert($site['siteType'] ?? SiteType::PHP);
        $rootDirectory = DomainValidator::assertRootDirectory($site['rootDirectory']);
        $http3 = $site['http3'];

        $phpVersion = null;
        $port = null;
        $appPort = null;
        $appCommand = null;
        $reverseProxyUrl = null;

        if (SiteType::isPhp($siteType)) {
            $phpVersion = DomainValidator::assertPhpVersion($site['phpVersion'] ?? DomainValidator::DEFAULT_PHP);
            $port = $site['phpFpmPort'] ?? throw new RuntimeException('A PHP site needs a PHP-FPM port.');
        } elseif (SiteType::isApplication($siteType)) {
            $appPort = $site['appPort'] ?? throw new RuntimeException('A Node.js/Python site needs an application port.');
            $appCommand = self::assertAppCommand($site['appCommand'] ?? '');
        } elseif ($siteType === SiteType::REVERSE_PROXY) {
            $reverseProxyUrl = self::assertProxyUrl($site['reverseProxyUrl'] ?? '');
        }

        if (!$this->nginx->isInstalled()) {
            throw new RuntimeException('nginx is not installed; run the OpenHosting installer first.');
        }

        if ($phpVersion !== null && !$this->fpm->isInstalled($phpVersion)) {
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
        $systemdUnit = SiteType::isApplication($siteType) ? SystemdUnit::nameForDomain($domain) : null;

        $userCreated = $this->users->create($siteUser, $site['password'], $site['sshKeys'], $log);
        $home = $this->users->homeDirectory($siteUser);
        $documentRoot = $this->users->createSkeleton($siteUser, $domain, $rootDirectory);

        $log(sprintf('Document root: %s', $documentRoot));

        try {
            $poolPath = null;

            if ($phpVersion !== null && $port !== null) {
                $poolPath = $this->fpm->write($phpVersion, $domain, $siteUser, $documentRoot, $home, $port);
                $log(sprintf('PHP %s pool running as "%s" on 127.0.0.1:%d: %s', $phpVersion, $siteUser, $port, $poolPath));
            }

            if ($siteType === SiteType::PHP) {
                $http3 = $this->publish(
                    $domain,
                    $siteUser,
                    $vhostPath,
                    $enabledPath,
                    $documentRoot,
                    (string) $phpVersion,
                    $rootDirectory,
                    (int) $port,
                    $http3,
                    $log,
                );
            } elseif ($siteType === SiteType::WORDPRESS) {
                $http3 = $this->publishRendered(
                    $domain,
                    $vhostPath,
                    $enabledPath,
                    fn (bool $mode): string => $this->renderer->renderPhpSite([
                        'domain' => $domain,
                        'siteUser' => $siteUser,
                        'root' => $documentRoot,
                        'phpVersion' => (string) $phpVersion,
                        'phpFpmPort' => (int) $port,
                        'rootDirectory' => $rootDirectory,
                        'http3' => $mode,
                        'altSvc' => $mode && $this->certificates->isTrusted($domain),
                        'template' => 'wordpress/generic.tpl',
                    ]),
                    $http3,
                    $log,
                );
            } elseif (SiteType::isApplication($siteType) && $appPort !== null) {
                $unitPath = $this->writeApplicationUnit($siteType, $domain, $siteUser, $home, $documentRoot, $appCommand ?? '');
                $log(sprintf('%s application unit: %s', SiteType::label($siteType), $unitPath));
                $http3 = $this->publishRendered(
                    $domain,
                    $vhostPath,
                    $enabledPath,
                    fn (bool $mode): string => $this->renderer->renderProxySite([
                        'domain' => $domain,
                        'siteUser' => $siteUser,
                        'root' => $documentRoot,
                        'rootDirectory' => $rootDirectory,
                        'appPort' => $appPort,
                        'siteType' => $siteType,
                        'http3' => $mode,
                        'altSvc' => $mode && $this->certificates->isTrusted($domain),
                    ]),
                    $http3,
                    $log,
                );
            } elseif ($siteType === SiteType::REVERSE_PROXY) {
                $http3 = $this->publishRendered(
                    $domain,
                    $vhostPath,
                    $enabledPath,
                    fn (bool $mode): string => $this->renderer->renderProxySite([
                        'domain' => $domain,
                        'siteUser' => $siteUser,
                        'root' => $documentRoot,
                        'rootDirectory' => $rootDirectory,
                        'proxyTarget' => (string) $reverseProxyUrl,
                        'siteType' => SiteType::REVERSE_PROXY,
                        'http3' => $mode,
                        'altSvc' => $mode && $this->certificates->isTrusted($domain),
                    ]),
                    $http3,
                    $log,
                );
            } else {
                $worker = $this->nginx->workerAccount();

                if ($worker !== null) {
                    $this->users->grantWebServerRead($siteUser, $documentRoot, $worker, $log);
                }

                $http3 = $this->publishRendered(
                    $domain,
                    $vhostPath,
                    $enabledPath,
                    fn (bool $mode): string => $this->renderer->renderStaticSite([
                        'domain' => $domain,
                        'siteUser' => $siteUser,
                        'root' => $documentRoot,
                        'rootDirectory' => $rootDirectory,
                        'http3' => $mode,
                        'altSvc' => $mode && $this->certificates->isTrusted($domain),
                    ]),
                    $http3,
                    $log,
                );
            }
        } catch (Throwable $exception) {
            $this->rollback(
                $phpVersion,
                $systemdUnit,
                $domain,
                $siteUser,
                $vhostPath,
                $enabledPath,
                $previousVhost,
                $previousLink,
                $userCreated,
                $log,
            );

            throw $exception;
        }

        $status = new SiteStatus(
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
            http3: $http3,
            siteType: $siteType,
            appPort: $appPort,
            appCommand: $appCommand,
            reverseProxyUrl: $reverseProxyUrl,
            systemdUnit: $systemdUnit,
        );
        $this->persistMetadata($status, $log);

        return $status;
    }

    /**
     * Re-render and reload the vhost of an existing site without touching the
     * account, pool or application unit. Certificate renewal uses this to turn
     * on Alt-Svc/HSTS once a trusted certificate exists.
     *
     * @param callable(string): void $log
     */
    public function refresh(SiteSummary $site, callable $log): bool
    {
        $domain = DomainValidator::assertDomain($site->domain);
        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);
        $documentRoot = $site->documentRoot();
        $http3 = $site->http3;

        $render = match (true) {
            $site->isPhp() => fn (bool $mode): string => $this->renderer->renderPhpSite([
                'domain' => $domain,
                'siteUser' => $site->siteUser,
                'root' => $documentRoot,
                'phpVersion' => $site->phpVersion ?? DomainValidator::DEFAULT_PHP,
                'phpFpmPort' => $site->phpFpmPort ?? 9000,
                'rootDirectory' => $site->rootDirectory,
                'http3' => $mode,
                'altSvc' => $mode && $this->certificates->isTrusted($domain),
                'template' => $site->siteType === SiteType::WORDPRESS ? 'wordpress/generic.tpl' : 'php/generic.tpl',
            ]),
            $site->isApplication() => fn (bool $mode): string => $this->renderer->renderProxySite([
                'domain' => $domain,
                'siteUser' => $site->siteUser,
                'root' => $documentRoot,
                'rootDirectory' => $site->rootDirectory,
                'appPort' => $site->appPort ?? 3000,
                'siteType' => $site->siteType,
                'http3' => $mode,
                'altSvc' => $mode && $this->certificates->isTrusted($domain),
            ]),
            $site->siteType === SiteType::REVERSE_PROXY => fn (bool $mode): string => $this->renderer->renderProxySite([
                'domain' => $domain,
                'siteUser' => $site->siteUser,
                'root' => $documentRoot,
                'rootDirectory' => $site->rootDirectory,
                'proxyTarget' => $site->reverseProxyUrl ?? '',
                'siteType' => SiteType::REVERSE_PROXY,
                'http3' => $mode,
                'altSvc' => $mode && $this->certificates->isTrusted($domain),
            ]),
            default => fn (bool $mode): string => $this->renderer->renderStaticSite([
                'domain' => $domain,
                'siteUser' => $site->siteUser,
                'root' => $documentRoot,
                'rootDirectory' => $site->rootDirectory,
                'http3' => $mode,
                'altSvc' => $mode && $this->certificates->isTrusted($domain),
            ]),
        };

        return $this->publishRendered($domain, $vhostPath, $enabledPath, $render, $http3, $log);
    }

    /**
     * Change the settings of a non-PHP site: document root and HTTP/3 for every
     * type, the application port/command for Node.js/Python, the upstream URL
     * for a reverse proxy.
     *
     * The unit is rewritten and restarted before the vhost is pointed at the new
     * port. On any failure the previous unit and vhost are restored, so a
     * rejected change never leaves the site with half of the new settings.
     *
     * @param array{
     *     rootDirectory?: string,
     *     http3?: bool,
     *     appPort?: int,
     *     appCommand?: string,
     *     reverseProxyUrl?: string
     * } $changes
     * @param callable(string): void $log
     */
    public function update(SiteSummary $site, array $changes, callable $log): SiteStatus
    {
        if ($site->isPhp()) {
            throw new RuntimeException(sprintf('%s is a PHP site; use "site:update:php" instead.', $site->domain));
        }

        $domain = DomainValidator::assertDomain($site->domain);
        $rootDirectory = DomainValidator::assertRootDirectory($changes['rootDirectory'] ?? $site->rootDirectory);
        $http3 = $changes['http3'] ?? $site->http3;
        $appPort = $changes['appPort'] ?? $site->appPort;
        $appCommand = $changes['appCommand'] ?? $site->appCommand;
        $reverseProxyUrl = $changes['reverseProxyUrl'] ?? $site->reverseProxyUrl;

        if ($site->isApplication()) {
            if ($appPort === null) {
                throw new RuntimeException('A Node.js/Python site needs an application port.');
            }

            $appCommand = self::assertAppCommand($appCommand ?? '');
        }

        if ($site->siteType === SiteType::REVERSE_PROXY) {
            $reverseProxyUrl = self::assertProxyUrl($reverseProxyUrl ?? '');
        }

        $this->users->assertUsable($site->siteUser);
        $documentRoot = $this->users->ensureDocumentRoot($site->siteUser, $domain, $rootDirectory);
        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);
        $previousVhost = is_file($vhostPath) ? (string) file_get_contents($vhostPath) : null;
        $previousLink = is_link($enabledPath) ? (string) readlink($enabledPath) : null;
        $unitName = $site->isApplication() ? SystemdUnit::nameForDomain($domain) : null;
        $previousUnit = $unitName === null ? null : $this->systemd->contents($unitName);

        try {
            if ($site->isApplication() && $unitName !== null && $appPort !== null) {
                $this->writeApplicationUnit(
                    $site->siteType,
                    $domain,
                    $site->siteUser,
                    $this->users->homeDirectory($site->siteUser),
                    $documentRoot,
                    $appCommand ?? '',
                );
                $http3 = $this->publishRendered(
                    $domain,
                    $vhostPath,
                    $enabledPath,
                    fn (bool $mode): string => $this->renderer->renderProxySite([
                        'domain' => $domain,
                        'siteUser' => $site->siteUser,
                        'root' => $documentRoot,
                        'rootDirectory' => $rootDirectory,
                        'appPort' => $appPort,
                        'siteType' => $site->siteType,
                        'http3' => $mode,
                        'altSvc' => $mode && $this->certificates->isTrusted($domain),
                    ]),
                    $http3,
                    $log,
                );
            } elseif ($site->siteType === SiteType::REVERSE_PROXY) {
                $http3 = $this->publishRendered(
                    $domain,
                    $vhostPath,
                    $enabledPath,
                    fn (bool $mode): string => $this->renderer->renderProxySite([
                        'domain' => $domain,
                        'siteUser' => $site->siteUser,
                        'root' => $documentRoot,
                        'rootDirectory' => $rootDirectory,
                        'proxyTarget' => (string) $reverseProxyUrl,
                        'siteType' => SiteType::REVERSE_PROXY,
                        'http3' => $mode,
                        'altSvc' => $mode && $this->certificates->isTrusted($domain),
                    ]),
                    $http3,
                    $log,
                );
            } else {
                $worker = $this->nginx->workerAccount();

                if ($worker !== null) {
                    $this->users->grantWebServerRead($site->siteUser, $documentRoot, $worker, $log);
                }

                $http3 = $this->publishRendered(
                    $domain,
                    $vhostPath,
                    $enabledPath,
                    fn (bool $mode): string => $this->renderer->renderStaticSite([
                        'domain' => $domain,
                        'siteUser' => $site->siteUser,
                        'root' => $documentRoot,
                        'rootDirectory' => $rootDirectory,
                        'http3' => $mode,
                        'altSvc' => $mode && $this->certificates->isTrusted($domain),
                    ]),
                    $http3,
                    $log,
                );
            }
        } catch (Throwable $exception) {
            if ($unitName !== null) {
                if ($previousUnit === null) {
                    $this->systemd->remove($unitName);
                } else {
                    $this->systemd->apply($unitName, $previousUnit);
                }
            }

            $this->restore($vhostPath, $enabledPath, $previousVhost, $previousLink);
            $log('Rolled the application unit and the vhost back.');

            throw $exception;
        }

        $status = new SiteStatus(
            domain: $domain,
            siteUser: $site->siteUser,
            userCreated: false,
            documentRoot: $documentRoot,
            vhostPath: $vhostPath,
            vhostEnabled: is_link($enabledPath) && readlink($enabledPath) === $vhostPath,
            loaded: $this->nginx->isServerNameLoaded($domain),
            enabledDirectory: $this->enabledDirectory,
            http3: $http3,
            siteType: $site->siteType,
            appPort: $appPort,
            appCommand: $appCommand,
            reverseProxyUrl: $reverseProxyUrl,
            systemdUnit: $unitName,
        );
        $this->persistMetadata($status, $log);

        return $status;
    }

    public function vhostContents(string $domain): string
    {
        $path = $this->vhostPath($domain);

        if (!is_file($path)) {
            throw new RuntimeException(sprintf('There is no vhost for "%s" in %s.', $domain, $this->vhostDirectory));
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read "%s".', $path));
        }

        return $contents;
    }

    /**
     * Replace a vhost by hand, with the same syntax guard and rollback as any
     * generated change. This is the raw editor; `site:update:app` is the safe
     * path for ordinary settings.
     *
     * @param callable(string): void $log
     */
    public function replaceVhost(string $domain, string $contents, callable $log): void
    {
        $domain = DomainValidator::assertDomain($domain);

        if (trim($contents) === '') {
            throw new RuntimeException('Refusing to write an empty vhost.');
        }

        $path = $this->vhostPath($domain);
        $previous = is_file($path) ? (string) file_get_contents($path) : null;

        $this->writeContents($path, $contents);
        $test = $this->nginx->test();

        if (!$test->successful()) {
            if ($previous === null) {
                @unlink($path);
            } else {
                @file_put_contents($path, $previous);
                @chmod($path, 0644);
            }

            throw new RuntimeException(sprintf(
                'nginx rejected the edited vhost for %s (%s); the previous file was restored.',
                $domain,
                $test->describe(),
            ));
        }

        $reload = $this->nginx->reload();

        if (!$reload->successful()) {
            if ($previous === null) {
                @unlink($path);
            } else {
                @file_put_contents($path, $previous);
                @chmod($path, 0644);
            }

            if ($this->nginx->test()->successful()) {
                $this->nginx->reload();
            }

            throw new RuntimeException(sprintf(
                'Unable to reload nginx (%s); the previous vhost was restored.',
                $reload->describe(),
            ));
        }

        if (!$this->nginx->isServerNameLoaded($domain)) {
            $log(sprintf('Warning: "nginx -T" does not list %s after the edit.', $domain));
        }

        $log(sprintf('Vhost %s replaced and nginx reloaded.', $path));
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
        // Only the pool file of the *new* version is touched. When the version
        // changes this is normally absent, so a failed change removes it again
        // and leaves the old version's pool (and port) untouched.
        $previousPool = $this->poolContents($phpVersion, $domain);

        try {
            $poolPath = $this->fpm->write($phpVersion, $domain, $siteUser, $documentRoot, $home, $port);
            $log(sprintf('PHP %s pool running as "%s" on 127.0.0.1:%d: %s', $phpVersion, $siteUser, $port, $poolPath));

            $http3 = $this->publish($domain, $siteUser, $vhostPath, $enabledPath, $documentRoot, $phpVersion, $rootDirectory, $port, $http3, $log);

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

        $status = new SiteStatus(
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
            http3: $http3,
        );
        $this->persistMetadata($status, $log);

        return $status;
    }

    private function persistMetadata(SiteStatus $status, callable $log): void
    {
        try {
            $this->users->writeSiteMetadata($status->siteUser, $status->domain, [
                'domain' => $status->domain,
                'site_user' => $status->siteUser,
                'site_type' => $status->siteType,
                'document_root' => $status->documentRoot,
                'php_version' => $status->phpVersion,
                'php_fpm_port' => $status->phpFpmPort,
                'app_port' => $status->appPort,
                'app_command' => $status->appCommand,
                'reverse_proxy_url' => $status->reverseProxyUrl,
                'http3' => $status->http3,
                'url' => $status->url(),
            ]);
        } catch (Throwable $exception) {
            // The site is already serving; a metadata file only matters to
            // `ohsite`, so do not fail provisioning on it.
            $log(sprintf('Warning: could not write the site metadata for ohtsite: %s', $exception->getMessage()));
        }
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
        ?string $phpVersion,
        string $siteUser,
        bool $deleteSiteUser,
        callable $log,
    ): void {
        $domain = DomainValidator::assertDomain($domain);
        $phpVersion = $phpVersion === null ? null : DomainValidator::assertPhpVersion($phpVersion);
        $siteUser = DomainValidator::assertSiteUser($siteUser);

        $vhostPath = $this->vhostPath($domain);
        $enabledPath = $this->enabledPath($domain);

        if (is_link($enabledPath) || is_file($enabledPath)) {
            @unlink($enabledPath);
        }

        if (is_file($vhostPath)) {
            @unlink($vhostPath);
        }

        $this->systemd->remove(SystemdUnit::nameForDomain($domain));

        if ($phpVersion !== null) {
            $this->fpm->remove($phpVersion, $domain);
            $log(sprintf('Removed the vhost %s and the PHP %s pool.', $vhostPath, $phpVersion));
        } else {
            $log(sprintf('Removed the vhost %s and the application unit.', $vhostPath));
        }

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

        $this->users->removeSiteMetadata($siteUser, $domain);

        if ($deleteSiteUser) {
            $this->users->remove($siteUser, true, $log);
        }
    }

    /**
     * Render, enable and reload the vhost. Returns the HTTP/3 mode nginx really
     * accepted: a rejected QUIC configuration is retried without HTTP/3 and the
     * caller stores that value instead of the requested one.
     *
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
    ): bool {
        return $this->publishRendered(
            $domain,
            $vhostPath,
            $enabledPath,
            fn (bool $mode): string => $this->renderer->renderPhpSite([
                'domain' => $domain,
                'siteUser' => $siteUser,
                'root' => $documentRoot,
                'phpVersion' => $phpVersion,
                'phpFpmPort' => $port,
                'rootDirectory' => $rootDirectory,
                'http3' => $mode,
                // Advertising HTTP/3 with the self-signed placeholder makes
                // browsers try QUIC and fail, so Alt-Svc waits for a trusted
                // certificate.
                'altSvc' => $mode && $this->certificates->isTrusted($domain),
            ]),
            $http3,
            $log,
        );
    }

    /**
     * Shared publish path for every site type: ensure certificate material,
     * write the vhost, enable it, validate, reload and confirm that nginx
     * actually loaded the hostname. A rejected QUIC configuration is retried
     * once without HTTP/3.
     *
     * @param callable(bool): string $render receives the HTTP/3 mode
     * @param callable(string): void $log
     */
    private function publishRendered(
        string $domain,
        string $vhostPath,
        string $enabledPath,
        callable $render,
        bool $http3,
        callable $log,
    ): bool {
        $this->certificates->ensureDirectories();

        if (!$this->certificates->has($domain)) {
            $log(sprintf('No certificate for %s yet; writing a 1-day self-signed placeholder so nginx can load the vhost.', $domain));
            $this->certificates->createSelfSigned($domain);
        }

        $this->writeContents($vhostPath, $render($http3));
        $this->enable($vhostPath, $enabledPath);

        $test = $this->nginx->test();

        if (!$test->successful() && $http3) {
            // "nginx -V" lists --with-http_v3_module even when it is a dynamic
            // module that is not loaded, so retry once without QUIC.
            $log('nginx rejected the HTTP/3 vhost; retrying with plain TLS listeners.');
            $this->writeContents($vhostPath, $render(false));
            $test = $this->nginx->test();
            $http3 = false;

            if ($test->successful()) {
                $log('HTTP/3 is disabled for this site; the running nginx has no loaded http_v3 module.');
            }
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

        return $http3;
    }

    private function writeContents(string $path, string $contents): void
    {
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

    private function writeApplicationUnit(
        string $siteType,
        string $domain,
        string $siteUser,
        string $home,
        string $documentRoot,
        string $appCommand,
    ): string {
        $template = dirname(__DIR__, 2) . '/resources/systemd/app.service.tpl';
        $contents = Template::render(
            Template::load($template),
            [
                'site_type' => SiteType::label($siteType),
                'domain' => $domain,
                'site_user' => $siteUser,
                'home' => rtrim($home, '/'),
                'document_root' => rtrim($documentRoot, '/'),
                // systemd treats % as a specifier; doubling it keeps a literal
                // percent in an application command.
                'app_command' => str_replace('%', '%%', $appCommand),
            ],
            $template,
        );

        return $this->systemd->apply(SystemdUnit::nameForDomain($domain), $contents);
    }

    public static function assertAppCommand(string $command): string
    {
        $command = trim($command);

        if ($command === '') {
            throw new RuntimeException('A Node.js/Python site needs --app-command, for example "/usr/bin/node index.js".');
        }

        if (strlen($command) > 500) {
            throw new RuntimeException('The application command must not be longer than 500 characters.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $command) === 1) {
            throw new RuntimeException('The application command must not contain control characters or a newline.');
        }

        return $command;
    }

    public static function assertProxyUrl(string $url): string
    {
        $url = trim($url);

        if (strlen($url) > 255 || preg_match('/[\x00-\x1f\x7f\s]/', $url) === 1) {
            throw new RuntimeException('The reverse-proxy URL must be a single http:// or https:// URL without whitespace.');
        }

        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            throw new RuntimeException('The reverse-proxy URL must start with http:// or https:// and include a host.');
        }

        return $url;
    }

    /**
     * @param callable(string): void $log
     */
    private function rollback(
        ?string $phpVersion,
        ?string $systemdUnit,
        string $domain,
        string $siteUser,
        string $vhostPath,
        string $enabledPath,
        ?string $previousVhost,
        ?string $previousLink,
        bool $userCreated,
        callable $log,
    ): void {
        if ($phpVersion !== null) {
            $this->fpm->remove($phpVersion, $domain);
        }

        if ($systemdUnit !== null) {
            $this->systemd->remove($systemdUnit);
        }

        $this->restore($vhostPath, $enabledPath, $previousVhost, $previousLink);
        $log('Rolled the PHP-FPM pool, the application unit and the vhost back.');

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

<?php

declare(strict_types=1);

namespace OpenHosting\Nginx;

use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\Template;
use RuntimeException;

/**
 * Renders CloudPanel-compatible vhost templates.
 *
 * Placeholders use the CloudPanel contract ({{server_name}}, {{root}}, …) so
 * templates can be shared with the upstream vhost-templates repository, and
 * the first line is a JSON header that prefills the site wizard.
 *
 * HTTP/3 is enabled by default. Only the panel's catch-all server owns
 * "listen 443 quic reuseport"; site vhosts never emit reuseport, because nginx
 * refuses to start when two server blocks claim it.
 */
final class VhostRenderer
{
    public function __construct(private readonly string $templateDirectory)
    {
    }

    /**
     * @param array<string, string|int|bool> $variables
     */
    public function render(string $template, array $variables): string
    {
        return Template::render(Template::load($this->templateDirectory . '/' . $template), $variables, $template);
    }

    /**
     * @param array{
     *     domain: string,
     *     root: string,
     *     siteUser: string,
     *     phpVersion?: string,
     *     phpFpmPort?: int|string,
     *     rootDirectory?: string,
     *     http3?: bool,
     *     altSvc?: bool,
     *     template?: string,
     *     acmeWebroot?: string
     * } $site
     */
    public function renderPhpSite(array $site): string
    {
        $domain = DomainValidator::assertDomain($site['domain']);
        $root = rtrim($site['root'], '/');
        $phpVersion = DomainValidator::assertPhpVersion($site['phpVersion'] ?? DomainValidator::DEFAULT_PHP);
        $rootDirectory = $site['rootDirectory'] ?? 'public';
        $http3 = $site['http3'] ?? true;
        $altSvc = $site['altSvc'] ?? true;
        $template = $site['template'] ?? 'php/generic.tpl';

        $header = json_encode([
            'rootDirectory' => $rootDirectory,
            'phpVersion' => $phpVersion,
            'http3' => $http3,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->render($template, [
            'header' => $header,
            'server_name' => $domain,
            'root' => $root,
            'site_user' => $site['siteUser'],
            'php_version' => $phpVersion,
            'php_fpm_port' => (string) ($site['phpFpmPort'] ?? '9000'),
            'nginx_access_log' => sprintf('/home/%s/logs/%s.access.log', $site['siteUser'], $domain),
            'nginx_error_log' => sprintf('/home/%s/logs/%s.error.log', $site['siteUser'], $domain),
            'http3' => $http3 ? 'on' : 'off',
            'alt_svc_header' => $altSvc
                ? 'add_header Alt-Svc \'h3=":443"; ma=86400\' always;'
                : '# Alt-Svc is announced after a trusted certificate is installed',
            'root_directory' => $rootDirectory,
            'acme_webroot' => rtrim($site['acmeWebroot'] ?? '/var/lib/openhosting/acme', '/'),
        ]);
    }

    /**
     * A static site: no PHP-FPM, no proxy, nginx serves the document root.
     *
     * @param array{
     *     domain: string,
     *     root: string,
     *     siteUser: string,
     *     rootDirectory?: string,
     *     http3?: bool,
     *     altSvc?: bool,
     *     acmeWebroot?: string
     * } $site
     */
    public function renderStaticSite(array $site): string
    {
        $domain = DomainValidator::assertDomain($site['domain']);
        $root = rtrim($site['root'], '/');
        $http3 = $site['http3'] ?? true;
        $altSvc = $site['altSvc'] ?? true;

        $header = json_encode([
            'rootDirectory' => $site['rootDirectory'] ?? 'public',
            'siteType' => 'static',
            'http3' => $http3,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->render('static/generic.tpl', $this->siteVariables($site) + [
            'header' => $header,
            'server_name' => $domain,
            'root' => $root,
            'http3' => $http3 ? 'on' : 'off',
            'alt_svc_header' => self::altSvc($altSvc),
            'acme_webroot' => rtrim($site['acmeWebroot'] ?? '/var/lib/openhosting/acme', '/'),
        ]);
    }

    /**
     * A reverse-proxy, Node.js or Python site: nginx proxies every request to
     * an upstream application and serves the ACME challenge itself.
     *
     * @param array{
     *     domain: string,
     *     root: string,
     *     siteUser: string,
     *     proxyTarget?: string,
     *     appPort?: int,
     *     siteType?: string,
     *     rootDirectory?: string,
     *     http3?: bool,
     *     altSvc?: bool,
     *     acmeWebroot?: string
     * } $site
     */
    public function renderProxySite(array $site): string
    {
        $domain = DomainValidator::assertDomain($site['domain']);
        $root = rtrim($site['root'], '/');
        $http3 = $site['http3'] ?? true;
        $altSvc = $site['altSvc'] ?? true;
        $type = $site['siteType'] ?? 'reverse-proxy';
        $target = trim($site['proxyTarget'] ?? '');

        if ($target === '' && isset($site['appPort'])) {
            $target = 'http://127.0.0.1:' . $site['appPort'];
        }

        if ($target === '') {
            throw new RuntimeException('A proxy vhost needs a proxy target or an application port.');
        }

        $header = json_encode([
            'rootDirectory' => $site['rootDirectory'] ?? 'public',
            'siteType' => $type,
            'appPort' => $site['appPort'] ?? null,
            'http3' => $http3,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->render('proxy/generic.tpl', $this->siteVariables($site) + [
            'header' => $header,
            'server_name' => $domain,
            'root' => $root,
            'proxy_target' => $target,
            'http3' => $http3 ? 'on' : 'off',
            'alt_svc_header' => self::altSvc($altSvc),
            'acme_webroot' => rtrim($site['acmeWebroot'] ?? '/var/lib/openhosting/acme', '/'),
        ]);
    }

    /**
     * @param array<string, mixed> $site
     *
     * @return array<string, string>
     */
    private function siteVariables(array $site): array
    {
        $domain = DomainValidator::assertDomain($site['domain']);

        return [
            'site_user' => (string) $site['siteUser'],
            'nginx_access_log' => sprintf('/home/%s/logs/%s.access.log', $site['siteUser'], $domain),
            'nginx_error_log' => sprintf('/home/%s/logs/%s.error.log', $site['siteUser'], $domain),
        ];
    }

    private static function altSvc(bool $altSvc): string
    {
        return $altSvc
            ? 'add_header Alt-Svc \'h3=":443"; ma=86400\' always;'
            : '# Alt-Svc is announced after a trusted certificate is installed';
    }

    /**
     * Dashboard vhost for a custom domain (`ohctl panel:domain:set`).
     *
     * Unlike a site vhost this file also serves the ACME HTTP-01 challenge on
     * port 80, and it advertises HTTP/3 (Alt-Svc) and HSTS only once a trusted
     * certificate is installed - announcing h3 over a self-signed certificate
     * would make browsers fail closed.
     *
     * @param array{
     *     domain: string,
     *     panelRoot: string,
     *     certificate: string,
     *     certificateKey: string,
     *     phpSocket?: string,
     *     acmeWebroot?: string,
     *     logDirectory?: string,
     *     http3?: bool,
     *     trustedCertificate?: bool,
     *     template?: string
     * } $panel
     */
    public function renderPanelDomain(array $panel): string
    {
        $domain = DomainValidator::assertDomain($panel['domain']);
        $trusted = $panel['trustedCertificate'] ?? false;
        $http3 = $panel['http3'] ?? true;
        $logDirectory = rtrim($panel['logDirectory'] ?? '/var/log/openhosting', '/');
        $template = $panel['template'] ?? 'panel/domain.tpl';

        return $this->render($template, [
            'server_name' => $domain,
            'panel_root' => rtrim($panel['panelRoot'], '/'),
            'php_socket' => $panel['phpSocket'] ?? 'unix:/run/php/openhosting.sock',
            'acme_webroot' => rtrim($panel['acmeWebroot'] ?? '/var/lib/openhosting/acme', '/'),
            'certificate' => $panel['certificate'],
            'certificate_key' => $panel['certificateKey'],
            'nginx_access_log' => sprintf('%s/panel-access.log', $logDirectory),
            'nginx_error_log' => sprintf('%s/panel-error.log', $logDirectory),
            // A build without a *loaded* http_v3 module rejects both the QUIC
            // listeners and the http3 directive, so the two always move together.
            'quic_listen' => $http3
                ? "listen 443 quic;\n    listen [::]:443 quic;"
                : '# No QUIC listener: this nginx build has no loaded --with-http_v3_module',
            'http3_directive' => $http3
                ? 'http3 on;'
                : '# HTTP/3 is disabled on this nginx build',
            'alt_svc_header' => $trusted && $http3
                ? 'add_header Alt-Svc \'h3=":443"; ma=86400\' always;'
                : '# Alt-Svc is announced once a trusted certificate is installed',
            'hsts_header' => $trusted
                ? 'add_header Strict-Transport-Security "max-age=31536000" always;'
                : '# HSTS is enabled once a trusted certificate is installed',
        ]);
    }

}

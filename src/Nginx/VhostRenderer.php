<?php

declare(strict_types=1);

namespace OpenHosting\Nginx;

use OpenHosting\Support\DomainValidator;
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
        $contents = $this->load($template);

        $rendered = preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            function (array $match) use ($variables): string {
                $key = $match[1];

                if (!array_key_exists($key, $variables)) {
                    throw new RuntimeException(sprintf('Missing template variable "%s".', $key));
                }

                $value = $variables[$key];

                return match (true) {
                    is_bool($value) => $value ? 'true' : 'false',
                    default => (string) $value,
                };
            },
            $contents,
        );

        if ($rendered === null) {
            throw new RuntimeException(sprintf('Unable to render template "%s".', $template));
        }

        if (preg_match('/\{\{\s*[a-zA-Z0-9_]+\s*\}\}/', $rendered) === 1) {
            throw new RuntimeException(sprintf('Template "%s" still contains unresolved placeholders.', $template));
        }

        return $rendered;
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
     *     template?: string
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
        ]);
    }

    private function load(string $template): string
    {
        $path = $this->templateDirectory . '/' . $template;

        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Vhost template "%s" was not found.', $template));
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read vhost template "%s".', $template));
        }

        return $contents;
    }
}

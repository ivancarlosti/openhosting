<?php

declare(strict_types=1);

namespace OpenHosting\Nginx;

use OpenHosting\System\CommandResult;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;

/**
 * Read-only view of the installed nginx: which version is there, whether it was
 * built with HTTP/3, and whether a rendered vhost really is part of the
 * configuration nginx loaded.
 *
 * The panel globals file owns "listen 443 quic reuseport"; this class is what
 * commands use to prove that a newly written vhost is actually served instead of
 * silently ignored by an nginx that never included it.
 */
final class Nginx
{
    /** Directory the Debian and Ubuntu packages include from sites-enabled. */
    public const SITES_ENABLED_DIRECTORY = '/etc/nginx/sites-enabled';

    /** Directory every supported packaging includes; the safe fallback. */
    public const CONF_D_DIRECTORY = '/etc/nginx/conf.d';

    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly string $binary = '/usr/sbin/nginx',
        private readonly string $configurationFile = '/etc/nginx/nginx.conf',
    ) {
    }

    /**
     * Directory the installed nginx reads vhosts from.
     *
     * nginx.org packages ship a nginx.conf with "include /etc/nginx/conf.d/*.conf"
     * and nothing else, while the Debian and Ubuntu packages also include
     * sites-enabled/*. A vhost written to a directory nginx never includes is
     * accepted by "nginx -t" - the file itself is valid - and then serves
     * nothing, so the directory has to be read from the configuration instead of
     * assumed. conf.d is the answer when the file cannot be read: every
     * supported packaging includes it.
     */
    public function enabledVhostDirectory(): string
    {
        $configuration = @file_get_contents($this->configurationFile);

        if ($configuration === false) {
            return self::CONF_D_DIRECTORY;
        }

        if (preg_match('#^\s*include\s+[^;]*sites-enabled/#m', $configuration) === 1) {
            return self::SITES_ENABLED_DIRECTORY;
        }

        return self::CONF_D_DIRECTORY;
    }

    public function isInstalled(): bool
    {
        return is_executable($this->binary);
    }

    /**
     * The account nginx worker processes run as, for ACLs that let a static
     * site's 0700 home stay private while nginx can still read the document
     * root. Returns null when neither the configuration nor the host names an
     * account that exists.
     */
    public function workerAccount(): ?string
    {
        $configuration = @file_get_contents($this->configurationFile);

        if (is_string($configuration)
            && preg_match('/^\s*user\s+([A-Za-z0-9_.-]+)/m', $configuration, $matches) === 1
            && function_exists('posix_getpwnam')
            && posix_getpwnam($matches[1]) !== false
        ) {
            return $matches[1];
        }

        foreach (['www-data', 'nginx'] as $candidate) {
            if (function_exists('posix_getpwnam') && posix_getpwnam($candidate) !== false) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Server version as reported by "nginx -v" ("1.31.1"), or an empty string
     * when nginx is missing.
     */
    public function version(): string
    {
        $result = $this->runner->run([$this->binary, '-v']);
        $output = $result->errorOutput !== '' ? $result->errorOutput : $result->output;

        if (preg_match('#nginx/(\d+\.\d+(?:\.\d+)?)#', $output, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    /**
     * Full build options as printed by "nginx -V" (on stderr).
     */
    public function buildOptions(): string
    {
        $result = $this->runner->run([$this->binary, '-V']);

        return trim($result->errorOutput . "\n" . $result->output);
    }

    /**
     * HTTP/3 needs nginx >= 1.25.0 and --with-http_v3_module. The standalone
     * "http2 on;" directive needs >= 1.25.1, so both are required.
     */
    public function hasHttp3Support(): bool
    {
        if (!$this->isInstalled()) {
            return false;
        }

        $version = $this->version();

        if ($version === '' || version_compare($version, '1.25.1', '<')) {
            return false;
        }

        return str_contains($this->buildOptions(), '--with-http_v3_module');
    }

    public function test(): CommandResult
    {
        return $this->runner->run([$this->binary, '-t']);
    }

    public function reload(): CommandResult
    {
        return $this->runner->run([$this->binary, '-s', 'reload']);
    }

    /**
     * The configuration nginx currently has on disk, with includes expanded.
     */
    public function loadedConfiguration(): string
    {
        return $this->runner->run([$this->binary, '-T'])->output;
    }

    /**
     * True when "nginx -T" contains a "server_name" directive listing exactly
     * this hostname. Compared token by token instead of with a regular
     * expression so a domain can never be interpreted as a pattern.
     */
    public function isServerNameLoaded(string $domain): bool
    {
        $configuration = $this->loadedConfiguration();

        foreach (preg_split('/\R/', $configuration) ?: [] as $line) {
            $line = trim($line);

            if (!str_starts_with($line, 'server_name')) {
                continue;
            }

            $value = trim(substr($line, strlen('server_name')));
            $value = rtrim($value, ';');

            foreach (preg_split('/\s+/', $value) ?: [] as $name) {
                if ($name === $domain) {
                    return true;
                }
            }
        }

        return false;
    }
}

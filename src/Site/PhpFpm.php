<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\Template;
use OpenHosting\System\CommandResult;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use RuntimeException;

/**
 * One PHP-FPM pool per site, rendered from `resources/fpm/pool.tpl`.
 *
 * The pool is written next to the panel pool in `/etc/php/<version>/fpm/pool.d`
 * and is only activated after `php-fpm -t` accepted the whole configuration: a
 * pool that php-fpm refuses to load would leave every site on that version
 * without PHP, so a rejected pool is removed again and the tree is re-tested.
 */
final class PhpFpm
{
    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly string $poolTemplate = __DIR__ . '/../../resources/fpm/pool.tpl',
        private readonly string $poolDirectoryPattern = '/etc/php/%s/fpm/pool.d',
        private readonly string $binaryPattern = '/usr/sbin/php-fpm%s',
        private readonly string $servicePattern = 'php%s-fpm',
        private readonly string $systemctl = '/usr/bin/systemctl',
    ) {
    }

    public function poolDirectory(string $version): string
    {
        return sprintf($this->poolDirectoryPattern, DomainValidator::assertPhpVersion($version));
    }

    public function binary(string $version): string
    {
        return sprintf($this->binaryPattern, DomainValidator::assertPhpVersion($version));
    }

    public function service(string $version): string
    {
        return sprintf($this->servicePattern, DomainValidator::assertPhpVersion($version));
    }

    public function isInstalled(string $version): bool
    {
        return is_executable($this->binary($version));
    }

    public function poolPath(string $version, string $domain): string
    {
        return $this->poolDirectory($version) . '/' . DomainValidator::assertDomain($domain) . '.conf';
    }

    /**
     * Render, validate and activate the pool of one site.
     *
     * The pool is named after the domain, not after the account: a reused site
     * user owns several sites, and each of them needs its own document root and
     * loopback port.
     *
     * @return string path of the activated pool file
     */
    public function write(string $version, string $domain, string $siteUser, string $documentRoot, string $home, int $port): string
    {
        $version = DomainValidator::assertPhpVersion($version);
        $domain = DomainValidator::assertDomain($domain);
        $siteUser = DomainValidator::assertSiteUser($siteUser);

        if ($port < 1024 || $port > 65535) {
            throw new RuntimeException(sprintf('Invalid PHP-FPM port %d: site pools listen on 1024-65535.', $port));
        }

        $directory = $this->poolDirectory($version);

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create the pool directory "%s"; install php%s-fpm first.', $directory, $version));
        }

        $contents = Template::render(
            Template::load($this->poolTemplate),
            [
                'pool_name' => $domain,
                'site_user' => $siteUser,
                'php_fpm_port' => $port,
                'document_root' => $documentRoot,
                'log_directory' => rtrim($home, '/') . '/logs',
                'tmp_directory' => rtrim($home, '/') . '/tmp',
                'open_basedir' => rtrim($home, '/') . ':/tmp:/usr/share/php',
            ],
            $this->poolTemplate,
        );

        $path = $this->poolPath($version, $domain);
        $temporary = $path . '.new';

        if (@file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, 0644);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }

        $test = $this->test($version);

        if (!$test->successful()) {
            @unlink($path);
            // Best effort: prove the tree is loadable again before the caller
            // reports the failure, so one bad pool cannot poison the version.
            $this->test($version);

            throw new RuntimeException(sprintf(
                'php-fpm %s rejected the pool for "%s" (%s).',
                $version,
                $domain,
                $test->describe(),
            ));
        }

        $this->reload($version);

        return $path;
    }

    public function test(string $version): CommandResult
    {
        return $this->runner->run([$this->binary($version), '-t']);
    }

    public function reload(string $version): void
    {
        $version = DomainValidator::assertPhpVersion($version);
        $result = $this->runner->run([$this->systemctl, 'reload', $this->service($version)]);

        if (!$result->successful()) {
            throw new RuntimeException(sprintf('Unable to reload %s (%s).', $this->service($version), $result->describe()));
        }
    }

    /**
     * Roll a pool back: drop the file and reload only when the remaining
     * configuration is still valid.
     */
    public function remove(string $version, string $domain): void
    {
        $version = DomainValidator::assertPhpVersion($version);
        $path = $this->poolPath($version, $domain);

        if (is_file($path)) {
            @unlink($path);
        }

        if ($this->isInstalled($version) && $this->test($version)->successful()) {
            $this->runner->run([$this->systemctl, 'reload', $this->service($version)]);
        }
    }
}

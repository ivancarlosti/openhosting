<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Support\DomainValidator;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use RuntimeException;

/**
 * systemd units for the long-running application behind Node.js and Python
 * sites. The unit is the site's supervisor: nginx proxies to 127.0.0.1:<port>
 * and systemd keeps the process alive after a crash or a reboot.
 */
final class SystemdUnit
{
    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly string $directory = '/etc/systemd/system',
        private readonly string $systemctl = '/usr/bin/systemctl',
    ) {
    }

    public static function nameForDomain(string $domain): string
    {
        return 'openhosting-' . DomainValidator::assertDomain($domain) . '.service';
    }

    public function path(string $unitName): string
    {
        return rtrim($this->directory, '/') . '/' . $this->assertUnitName($unitName);
    }

    public function contents(string $unitName): ?string
    {
        $path = $this->path($unitName);

        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    /**
     * Write, enable and start (or restart) one unit. A rejected unit is removed
     * again so a failed site add does not leave a broken service behind.
     */
    public function apply(string $unitName, string $contents): string
    {
        $unitName = $this->assertUnitName($unitName);
        $path = $this->path($unitName);

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Unable to create the systemd directory "%s".', $this->directory));
        }

        $temporary = $path . '.tmp';

        if (@file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, 0644);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }

        $this->reload();

        $enable = $this->runner->run([$this->systemctl, 'enable', $unitName]);

        if (!$enable->successful()) {
            $this->remove($unitName);

            throw new RuntimeException(sprintf('Unable to enable %s (%s).', $unitName, $enable->describe()));
        }

        $restart = $this->runner->run([$this->systemctl, 'restart', $unitName]);

        if (!$restart->successful()) {
            $this->remove($unitName);

            throw new RuntimeException(sprintf('Unable to start %s (%s).', $unitName, $restart->describe()));
        }

        return $path;
    }

    public function remove(string $unitName): void
    {
        $unitName = $this->assertUnitName($unitName);
        $path = $this->path($unitName);

        if (is_file($path) || is_link($path)) {
            $this->runner->run([$this->systemctl, 'disable', '--now', $unitName]);
            @unlink($path);
            $this->reload();
        }
    }

    public function restart(string $unitName): void
    {
        $unitName = $this->assertUnitName($unitName);
        $result = $this->runner->run([$this->systemctl, 'restart', $unitName]);

        if (!$result->successful()) {
            throw new RuntimeException(sprintf('Unable to restart %s (%s).', $unitName, $result->describe()));
        }
    }

    public function reload(): void
    {
        $result = $this->runner->run([$this->systemctl, 'daemon-reload']);

        if (!$result->successful()) {
            throw new RuntimeException(sprintf('Unable to reload systemd (%s).', $result->describe()));
        }
    }

    private function assertUnitName(string $unitName): string
    {
        if (preg_match('/^openhosting-[a-z0-9][a-z0-9.-]*\.service$/', $unitName) !== 1) {
            throw new RuntimeException(sprintf('Refusing an unexpected systemd unit name "%s".', $unitName));
        }

        return $unitName;
    }
}

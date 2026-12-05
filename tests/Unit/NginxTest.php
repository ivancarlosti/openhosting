<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Nginx\Nginx;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;

final class NginxTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        $this->temporaryFiles = [];
    }

    public function testReadsTheVersionFromStderrBecauseNginxPrintsItThere(): void
    {
        self::assertSame('1.31.1', $this->nginx('1.31.1', '--with-http_v3_module')->version());
    }

    public function testDetectsHttp3Support(): void
    {
        self::assertTrue($this->nginx('1.31.1', 'configure arguments: --with-http_v3_module')->hasHttp3Support());
    }

    public function testRejectsBuildsWithoutTheHttp3Module(): void
    {
        self::assertFalse($this->nginx('1.31.1', 'configure arguments: --with-http_v2_module')->hasHttp3Support());
    }

    public function testRejectsNginxOlderThan1251BecauseHttp2OnDoesNotExistThere(): void
    {
        self::assertFalse($this->nginx('1.24.0', 'configure arguments: --with-http_v3_module')->hasHttp3Support());
    }

    public function testReportsAMissingNginxBinary(): void
    {
        $nginx = new Nginx(new RecordingCommandRunner(), '/nonexistent/nginx');

        self::assertFalse($nginx->isInstalled());
        self::assertFalse($nginx->hasHttp3Support());
        self::assertSame('', $nginx->version());
    }

    public function testFindsTheServerNameInTheLoadedConfiguration(): void
    {
        $configuration = <<<'CONF'
        # configuration file /etc/nginx/nginx.conf:
        server {
            listen 80 default_server;
            server_name _;
            return 444;
        }
        # configuration file /etc/nginx/sites-enabled/cp.example.com.conf:
        server {
            listen 443 ssl;
            server_name cp.example.com;
        }
        CONF;

        $nginx = $this->nginx('1.31.1', '--with-http_v3_module', configuration: $configuration);

        self::assertTrue($nginx->isServerNameLoaded('cp.example.com'));
        // Prefixes must not match: "cp.example.com" is not "cp.example.com.evil.net".
        self::assertFalse($nginx->isServerNameLoaded('cp.example.com.evil.net'));
        self::assertFalse($nginx->isServerNameLoaded('other.example.com'));
    }

    public function testSurfacesTestAndReloadFailures(): void
    {
        $runner = new RecordingCommandRunner(static fn (array $command): CommandResult => match ($command[1] ?? '') {
            '-t' => new CommandResult(1, '', 'nginx: [emerg] unknown directive "quic"'),
            '-s' => new CommandResult(1, '', 'nginx: [error] invalid PID number'),
            default => new CommandResult(0),
        });

        $nginx = new Nginx($runner, PHP_BINARY);

        self::assertSame('exit code 1: nginx: [emerg] unknown directive "quic"', $nginx->test()->describe());
        self::assertFalse($nginx->reload()->successful());
    }

    public function testReadsWhereNginxActuallyLoadsVhostsFrom(): void
    {
        // Debian and Ubuntu include both directories.
        self::assertSame(
            '/etc/nginx/sites-enabled',
            $this->nginxWithConfiguration(
                "include /etc/nginx/conf.d/*.conf;\ninclude /etc/nginx/sites-enabled/*;\n",
            )->enabledVhostDirectory(),
        );

        // nginx.org ships conf.d only, so a vhost linked into sites-enabled is
        // never read: that is what left the panel port unbound.
        self::assertSame(
            '/etc/nginx/conf.d',
            $this->nginxWithConfiguration("include /etc/nginx/conf.d/*.conf;\n")->enabledVhostDirectory(),
        );
    }

    public function testIgnoresACommentedOutInclude(): void
    {
        self::assertSame(
            '/etc/nginx/conf.d',
            $this->nginxWithConfiguration(
                "#include /etc/nginx/sites-enabled/*;\ninclude /etc/nginx/conf.d/*.conf;\n",
            )->enabledVhostDirectory(),
        );
    }

    public function testFallsBackToConfDBecauseEveryPackagingIncludesIt(): void
    {
        $nginx = new Nginx(new RecordingCommandRunner(), PHP_BINARY, '/nonexistent/nginx.conf');

        self::assertSame('/etc/nginx/conf.d', $nginx->enabledVhostDirectory());
    }

    private function nginxWithConfiguration(string $contents): Nginx
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'nginx-conf');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new Nginx(new RecordingCommandRunner(), PHP_BINARY, $path);
    }

    private function nginx(string $version, string $build, string $configuration = ''): Nginx
    {
        $runner = new RecordingCommandRunner(static fn (array $command): CommandResult => match ($command[1] ?? '') {
            '-v' => new CommandResult(0, '', sprintf('nginx version: nginx/%s', $version)),
            '-V' => new CommandResult(0, '', $build),
            '-T' => new CommandResult(0, $configuration),
            default => new CommandResult(0),
        });

        // PHP_BINARY exists and is executable, so isInstalled() is true while the
        // recording runner means nginx is never actually started.
        return new Nginx($runner, PHP_BINARY);
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\Site\LinuxUser;
use OpenHosting\Site\PhpFpm;
use OpenHosting\Site\SiteProvisioner;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SiteProvisionerTest extends TestCase
{
    private string $root;
    private string $phpFpmBinary;
    private RecordingCommandRunner $runner;
    private SiteProvisioner $provisioner;
    private bool $nginxAcceptsTheConfiguration = true;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openhosting-site-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/home', 0775, true);

        $this->phpFpmBinary = $this->root . '/php-fpm8.6';
        file_put_contents($this->phpFpmBinary, "#!/bin/sh\nexit 0\n");
        chmod($this->phpFpmBinary, 0755);

        // A site vhost needs certificate material; provisioning must not call
        // openssl when the certificate is already there.
        mkdir($this->root . '/ssl', 0770, true);
        file_put_contents($this->root . '/ssl/example.com.crt', 'placeholder');
        file_put_contents($this->root . '/ssl/example.com.key', 'placeholder');

        $this->runner = new RecordingCommandRunner(function (array $command): CommandResult {
            return match ($command[0]) {
                PHP_BINARY => $this->handleNginx($command),
                $this->phpFpmBinary => new CommandResult(0, 'configuration test is successful'),
                '/usr/bin/getent' => new CommandResult(2, '', ''),
                default => new CommandResult(0),
            };
        });

        $this->provisioner = $this->buildProvisioner();
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testProvisionsAUserAPoolAndAnEnabledVhost(): void
    {
        $messages = [];

        $status = $this->provisioner->apply($this->site(), function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        $home = $this->root . '/home/example-com';

        self::assertSame('example-com', $status->siteUser);
        self::assertTrue($status->userCreated);
        self::assertSame($home . '/htdocs/example.com/public', $status->documentRoot);
        self::assertDirectoryExists($status->documentRoot);
        self::assertSame($this->root . '/php/8.6/fpm/pool.d/example.com.conf', $status->poolPath);
        self::assertSame($this->root . '/sites-available/example.com.conf', $status->vhostPath);
        self::assertFileExists($status->vhostPath);
        self::assertTrue($status->vhostEnabled);
        self::assertTrue($status->loaded);
        self::assertTrue($status->isActive());
        self::assertSame('https://example.com', $status->url());

        self::assertTrue($this->runner->ran('--create-home'));
        self::assertTrue($this->runner->ran('chown -R example-com:example-com ' . $home));
        self::assertTrue($this->runner->ran('systemctl reload php8.6-fpm'));
        self::assertTrue($this->runner->ran(PHP_BINARY . ' -s reload'));
        self::assertStringContainsString('pool running as "example-com" on 127.0.0.1:9101', implode("\n", $messages));

        $pool = (string) file_get_contents($status->poolPath);
        self::assertStringContainsString('user = example-com', $pool);
        self::assertStringContainsString('listen = 127.0.0.1:9101', $pool);

        $vhost = (string) file_get_contents($status->vhostPath);
        self::assertStringContainsString('server_name example.com;', $vhost);
        self::assertStringContainsString('root ' . $status->documentRoot . ';', $vhost);
        self::assertStringContainsString('fastcgi_pass 127.0.0.1:9101;', $vhost);
        self::assertStringNotContainsString('{{', $vhost);
    }

    public function testRollsThePoolAndTheVhostBackWhenNginxRejectsThem(): void
    {
        $this->nginxAcceptsTheConfiguration = false;
        $messages = [];

        try {
            $this->provisioner->apply($this->site(), function (string $message) use (&$messages): void {
                $messages[] = $message;
            });

            self::fail('A rejected vhost must not be reported as provisioned.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('nginx rejected the vhost for example.com', $exception->getMessage());
        }

        self::assertFileDoesNotExist($this->root . '/sites-available/example.com.conf');
        self::assertFileDoesNotExist($this->root . '/sites-enabled/example.com.conf');
        self::assertFileDoesNotExist($this->root . '/php/8.6/fpm/pool.d/example.com.conf');
        self::assertStringContainsString('left in place', implode("\n", $messages));
    }

    public function testRefusesAWebServerWithoutPhpFpmForTheRequestedVersion(): void
    {
        $provisioner = $this->buildProvisioner(new PhpFpm(
            $this->runner,
            dirname(__DIR__, 2) . '/resources/fpm/pool.tpl',
            poolDirectoryPattern: $this->root . '/php/%s/fpm/pool.d',
            binaryPattern: $this->root . '/absent-php-fpm%s',
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('php8.6-fpm is not installed');

        $provisioner->apply($this->site(), static function (string $message): void {
        });
    }

    /**
     * @return array{
     *     domain: string,
     *     siteUser: string,
     *     phpVersion: string,
     *     phpFpmPort: int,
     *     rootDirectory: string,
     *     http3: bool,
     *     password: string|null,
     *     sshKeys: list<string>
     * }
     */
    private function site(): array
    {
        return [
            'domain' => 'example.com',
            'siteUser' => 'example-com',
            'phpVersion' => '8.6',
            'phpFpmPort' => 9101,
            'rootDirectory' => 'public',
            'http3' => true,
            'password' => null,
            'sshKeys' => [],
        ];
    }

    /**
     * @param array<int, string> $command
     */
    private function handleNginx(array $command): CommandResult
    {
        $action = $command[1] ?? '';

        return match (true) {
            $action === '-t' && !$this->nginxAcceptsTheConfiguration => new CommandResult(1, '', 'nginx: [emerg] invalid configuration'),
            $action === '-T' => new CommandResult(0, "server {\n    server_name example.com;\n}\n"),
            $action === '-v' => new CommandResult(0, '', 'nginx version: nginx/1.31.1'),
            $action === '-V' => new CommandResult(0, '', "nginx version: nginx/1.31.1\nconfigure arguments: --with-http_v3_module"),
            default => new CommandResult(0),
        };
    }

    private function buildProvisioner(?PhpFpm $fpm = null): SiteProvisioner
    {
        return new SiteProvisioner(
            nginx: new Nginx($this->runner, PHP_BINARY),
            renderer: new VhostRenderer(dirname(__DIR__, 2) . '/resources/vhosts'),
            users: new LinuxUser($this->runner, homeBase: $this->root . '/home'),
            fpm: $fpm ?? new PhpFpm(
                $this->runner,
                dirname(__DIR__, 2) . '/resources/fpm/pool.tpl',
                poolDirectoryPattern: $this->root . '/php/%s/fpm/pool.d',
                binaryPattern: $this->root . '/php-fpm%s',
            ),
            certificates: new CertificateStore($this->runner, $this->root . '/ssl', $this->root . '/acme'),
            vhostDirectory: $this->root . '/sites-available',
            enabledDirectory: $this->root . '/sites-enabled',
        );
    }

    private function delete(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->delete($path . '/' . $entry);
        }

        @rmdir($path);
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\Site\LinuxUser;
use OpenHosting\Site\PhpFpm;
use OpenHosting\Site\SiteProvisioner;
use OpenHosting\Site\SiteType;
use OpenHosting\Site\SystemdUnit;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The non-PHP site types, driven through the same provisioner with a recording
 * runner. No useradd, systemd, nginx or setfacl is executed.
 */
final class SiteProvisionerTypesTest extends TestCase
{
    private string $root;
    private RecordingCommandRunner $runner;
    private SiteProvisioner $provisioner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openhosting-types-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/home', 0775, true);
        mkdir($this->root . '/ssl', 0770, true);

        foreach (['static.example.com', 'node.example.com', 'proxy.example.com'] as $domain) {
            file_put_contents($this->root . '/ssl/' . $domain . '.crt', 'placeholder');
            file_put_contents($this->root . '/ssl/' . $domain . '.key', 'placeholder');
        }

        $this->runner = new RecordingCommandRunner(function (array $command): CommandResult {
            return match ($command[0]) {
                PHP_BINARY => $this->nginx($command),
                '/usr/bin/getent' => new CommandResult(2),
                '/usr/bin/id' => new CommandResult(0, ($command[2] ?? 'site') . "\n"),
                default => new CommandResult(0),
            };
        });

        $this->provisioner = new SiteProvisioner(
            nginx: new Nginx($this->runner, PHP_BINARY),
            renderer: new VhostRenderer(dirname(__DIR__, 2) . '/resources/vhosts'),
            users: new LinuxUser($this->runner, homeBase: $this->root . '/home'),
            fpm: new PhpFpm(
                $this->runner,
                dirname(__DIR__, 2) . '/resources/fpm/pool.tpl',
                poolDirectoryPattern: $this->root . '/php/%s/fpm/pool.d',
                binaryPattern: $this->root . '/php-fpm%s',
            ),
            certificates: new CertificateStore($this->runner, $this->root . '/ssl', $this->root . '/acme'),
            systemd: new SystemdUnit($this->runner, $this->root . '/systemd', '/usr/bin/systemctl'),
            vhostDirectory: $this->root . '/sites-available',
            enabledDirectory: $this->root . '/sites-enabled',
        );
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testProvisionsAStaticSiteWithoutAPhpPool(): void
    {
        $status = $this->provisioner->apply([
            'domain' => 'static.example.com',
            'siteUser' => 'static-example-com',
            'siteType' => SiteType::STATIC,
            'rootDirectory' => 'public',
            'http3' => true,
            'password' => null,
            'sshKeys' => [],
        ], static function (string $message): void {
        });

        self::assertSame(SiteType::STATIC, $status->siteType);
        self::assertNull($status->phpVersion);
        self::assertNull($status->phpFpmPort);
        self::assertDirectoryDoesNotExist($this->root . '/php/8.6/fpm/pool.d');
        self::assertStringContainsString('try_files $uri $uri/ =404;', (string) file_get_contents($status->vhostPath));
        self::assertStringNotContainsString('fastcgi_pass', (string) file_get_contents($status->vhostPath));
        self::assertTrue($this->runner->ran('/usr/bin/setfacl -R -m u:' . $this->webUser() . ':rX ' . $status->documentRoot));
    }

    public function testProvisionsANodeSiteWithASystemdUnit(): void
    {
        $status = $this->provisioner->apply([
            'domain' => 'node.example.com',
            'siteUser' => 'node-example-com',
            'siteType' => SiteType::NODEJS,
            'rootDirectory' => 'public',
            'http3' => true,
            'password' => null,
            'sshKeys' => [],
            'appPort' => 3100,
            'appCommand' => '/usr/local/bin/node index.js',
        ], static function (string $message): void {
        });

        self::assertSame(SiteType::NODEJS, $status->siteType);
        self::assertSame(3100, $status->appPort);
        self::assertSame('/usr/local/bin/node index.js', $status->appCommand);
        self::assertSame('openhosting-node.example.com.service', $status->systemdUnit);
        $unit = $this->root . '/systemd/' . (string) $status->systemdUnit;
        self::assertFileExists($unit);
        self::assertStringContainsString('ExecStart=/usr/local/bin/node index.js', (string) file_get_contents($unit));
        self::assertStringContainsString('proxy_pass http://127.0.0.1:3100;', (string) file_get_contents($status->vhostPath));
        self::assertTrue($this->runner->ran('/usr/bin/systemctl restart openhosting-node.example.com.service'));
    }

    public function testUpdatesANodeSitePortAndCommand(): void
    {
        $status = $this->provisioner->apply([
            'domain' => 'node.example.com',
            'siteUser' => 'node-example-com',
            'siteType' => SiteType::NODEJS,
            'rootDirectory' => 'public',
            'http3' => true,
            'password' => null,
            'sshKeys' => [],
            'appPort' => 3100,
            'appCommand' => '/usr/local/bin/node index.js',
        ], static function (string $message): void {
        });

        $site = new \OpenHosting\Site\SiteSummary(
            domain: $status->domain,
            siteUser: $status->siteUser,
            siteType: $status->siteType,
            phpVersion: $status->phpVersion,
            rootDirectory: 'public',
            phpFpmPort: $status->phpFpmPort,
            http3: $status->http3,
            appPort: $status->appPort,
            appCommand: $status->appCommand,
        );

        $updated = $this->provisioner->update($site, [
            'appPort' => 3110,
            'appCommand' => '/usr/local/bin/node server.js',
            'rootDirectory' => 'web',
        ], static function (string $message): void {
        });

        self::assertSame(3110, $updated->appPort);
        self::assertSame('/usr/local/bin/node server.js', $updated->appCommand);
        self::assertStringContainsString('/home/node-example-com/htdocs/node.example.com/web', $updated->documentRoot);
        self::assertStringContainsString('proxy_pass http://127.0.0.1:3110;', (string) file_get_contents($updated->vhostPath));
        self::assertStringContainsString('ExecStart=/usr/local/bin/node server.js', (string) file_get_contents((string) ($updated->systemdUnit === null ? '' : $this->root . '/systemd/' . $updated->systemdUnit)));
    }

    public function testUpdatesAStaticDocumentRoot(): void
    {
        $status = $this->provisioner->apply([
            'domain' => 'static.example.com',
            'siteUser' => 'static-example-com',
            'siteType' => SiteType::STATIC,
            'rootDirectory' => 'public',
            'http3' => true,
            'password' => null,
            'sshKeys' => [],
        ], static function (string $message): void {
        });

        $site = new \OpenHosting\Site\SiteSummary(
            domain: $status->domain,
            siteUser: $status->siteUser,
            siteType: $status->siteType,
            phpVersion: $status->phpVersion,
            rootDirectory: 'public',
            http3: $status->http3,
        );

        $updated = $this->provisioner->update($site, ['rootDirectory' => 'web'], static function (string $message): void {
        });

        self::assertStringContainsString('/home/static-example-com/htdocs/static.example.com/web', $updated->documentRoot);
        self::assertStringContainsString('root ' . $updated->documentRoot . ';', (string) file_get_contents($updated->vhostPath));
    }

    public function testRejectsAReverseProxyWithoutAValidUpstream(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('http:// or https://');

        $this->provisioner->apply([
            'domain' => 'proxy.example.com',
            'siteUser' => 'proxy-example-com',
            'siteType' => SiteType::REVERSE_PROXY,
            'rootDirectory' => 'public',
            'http3' => true,
            'password' => null,
            'sshKeys' => [],
            'reverseProxyUrl' => 'file:///etc/passwd',
        ], static function (string $message): void {
        });
    }

    public function testRejectsAnApplicationWithoutACommand(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('--app-command');

        $this->provisioner->apply([
            'domain' => 'node.example.com',
            'siteUser' => 'node-example-com',
            'siteType' => SiteType::NODEJS,
            'rootDirectory' => 'public',
            'http3' => true,
            'password' => null,
            'sshKeys' => [],
            'appPort' => 3100,
            'appCommand' => '',
        ], static function (string $message): void {
        });
    }

    /**
     * @param array<int, string> $command
     */
    private function nginx(array $command): CommandResult
    {
        return match ($command[1] ?? '') {
            '-T' => new CommandResult(0, "server {\n    server_name static.example.com node.example.com proxy.example.com;\n}\n"),
            '-v' => new CommandResult(0, '', 'nginx version: nginx/1.31.1'),
            '-V' => new CommandResult(0, '', "nginx version: nginx/1.31.1\nconfigure arguments: --with-http_v3_module"),
            default => new CommandResult(0),
        };
    }

    private function webUser(): string
    {
        return (new Nginx($this->runner, PHP_BINARY))->workerAccount() ?? 'www-data';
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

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

    /** @var array<string, int> accounts `getent passwd` knows about, by uid */
    private array $accounts = [];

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
                '/usr/bin/getent' => $this->handleGetent($command),
                '/usr/bin/id' => new CommandResult(0, ($command[2] ?? '') . "\n"),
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

    public function testChangesThePhpVersionAndDropsThePoolOfThePreviousOne(): void
    {
        $this->phpFpmStub('8.5');
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });
        $messages = [];

        $status = $this->provisioner->change([
            'domain' => 'example.com',
            'siteUser' => 'example-com',
            'phpVersion' => '8.5',
            'phpFpmPort' => 9101,
            'rootDirectory' => 'web',
            'http3' => false,
            'previousPhpVersion' => '8.6',
        ], function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertSame('8.5', $status->phpVersion);
        self::assertSame($this->root . '/home/example-com/htdocs/example.com/web', $status->documentRoot);
        self::assertDirectoryExists($status->documentRoot);
        self::assertFileExists($this->root . '/php/8.5/fpm/pool.d/example.com.conf');
        self::assertFileDoesNotExist($this->root . '/php/8.6/fpm/pool.d/example.com.conf');
        self::assertTrue($this->runner->ran('systemctl reload php8.5-fpm'));

        $vhost = (string) file_get_contents($status->vhostPath);
        self::assertStringContainsString('root ' . $status->documentRoot . ';', $vhost);
        // QUIC is listened on unconditionally, but HTTP/3 has to be switched off
        // and no Alt-Svc may be advertised once the flag is gone.
        self::assertStringContainsString('http3 off;', $vhost);
        self::assertStringNotContainsString('add_header Alt-Svc', $vhost);
        self::assertStringContainsString('Removed the PHP 8.6 pool of example.com.', implode("\n", $messages));
    }

    public function testRestoresThePreviousPoolAndVhostWhenASettingChangeIsRefused(): void
    {
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });

        $vhostPath = $this->root . '/sites-available/example.com.conf';
        $poolPath = $this->root . '/php/8.6/fpm/pool.d/example.com.conf';
        $vhostBefore = (string) file_get_contents($vhostPath);
        $poolBefore = (string) file_get_contents($poolPath);

        $this->nginxAcceptsTheConfiguration = false;
        $messages = [];

        try {
            $this->provisioner->change([
                'domain' => 'example.com',
                'siteUser' => 'example-com',
                'phpVersion' => '8.6',
                'phpFpmPort' => 9101,
                'rootDirectory' => 'web',
                'http3' => true,
                'previousPhpVersion' => '8.6',
            ], function (string $message) use (&$messages): void {
                $messages[] = $message;
            });

            self::fail('A rejected vhost must not be reported as an applied change.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('nginx rejected the vhost for example.com', $exception->getMessage());
        }

        self::assertSame($vhostBefore, (string) file_get_contents($vhostPath));
        self::assertSame($poolBefore, (string) file_get_contents($poolPath));
        self::assertSame($vhostPath, readlink($this->root . '/sites-enabled/example.com.conf'));
        self::assertStringContainsString('Rolled the PHP-FPM pool and the vhost back.', implode("\n", $messages));
    }

    public function testAFailedPhpVersionChangeKeepsTheOldPoolAndRemovesTheNewOne(): void
    {
        $this->phpFpmStub('8.5');
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });

        $oldPool = $this->root . '/php/8.6/fpm/pool.d/example.com.conf';
        $newPool = $this->root . '/php/8.5/fpm/pool.d/example.com.conf';
        $oldContents = (string) file_get_contents($oldPool);

        $this->nginxAcceptsTheConfiguration = false;

        try {
            $this->provisioner->change([
                'domain' => 'example.com',
                'siteUser' => 'example-com',
                'phpVersion' => '8.5',
                'phpFpmPort' => 9102,
                'rootDirectory' => 'public',
                'http3' => true,
                'previousPhpVersion' => '8.6',
            ], static function (string $message): void {
            });

            self::fail('A rejected version change must fail.');
        } catch (RuntimeException) {
            // Expected: nginx rejects the new vhost.
        }

        self::assertSame($oldContents, (string) file_get_contents($oldPool));
        self::assertFileDoesNotExist($newPool);
    }

    public function testSuspendsAndResumesASiteThroughItsEnabledLink(): void
    {
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });

        $vhostPath = $this->root . '/sites-available/example.com.conf';
        $enabledPath = $this->root . '/sites-enabled/example.com.conf';
        $messages = [];

        $this->provisioner->suspend('example.com', function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        // Suspended, not deleted: the vhost file stays so resume() has something
        // to enable again.
        self::assertFileExists($vhostPath);
        self::assertFalse(is_link($enabledPath));
        self::assertTrue($this->runner->ran(PHP_BINARY . ' -s reload'));
        self::assertStringContainsString('Suspended example.com', implode("\n", $messages));

        $resumed = [];
        $this->provisioner->resume('example.com', function (string $message) use (&$resumed): void {
            $resumed[] = $message;
        });

        self::assertTrue(is_link($enabledPath));
        self::assertSame($vhostPath, readlink($enabledPath));
        self::assertStringContainsString('Resumed example.com', implode("\n", $resumed));
    }

    public function testSuspendingASiteThatIsNotEnabledChangesNothing(): void
    {
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });

        $this->provisioner->suspend('example.com', static function (string $message): void {
        });
        $messages = [];

        $this->provisioner->suspend('example.com', function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertStringContainsString('already suspended', implode("\n", $messages));
    }

    public function testARejectedNginxTestPutsTheSuspensionBack(): void
    {
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });

        $this->nginxAcceptsTheConfiguration = false;

        try {
            $this->provisioner->suspend('example.com', static function (string $message): void {
            });

            self::fail('A suspension nginx refuses must not be reported as done.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('could not be suspended', $exception->getMessage());
        }

        self::assertTrue(is_link($this->root . '/sites-enabled/example.com.conf'));
    }

    public function testResumingASiteWithoutAVhostIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('There is no vhost for example.com');

        $this->provisioner->resume('example.com', static function (string $message): void {
        });
    }

    public function testRemovesTheVhostAndThePoolButKeepsTheSiteUserByDefault(): void
    {
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });
        $messages = [];

        $this->provisioner->remove('example.com', '8.6', 'example-com', false, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertFileDoesNotExist($this->root . '/sites-available/example.com.conf');
        self::assertFalse(is_link($this->root . '/sites-enabled/example.com.conf'));
        self::assertFileDoesNotExist($this->root . '/php/8.6/fpm/pool.d/example.com.conf');
        self::assertStringContainsString('Removed the vhost', implode("\n", $messages));
        // Files and account are kept unless the operator asks for the account.
        self::assertSame(0, $this->userdelCount());
    }

    public function testDeletesTheSiteUserWhenThatIsRequested(): void
    {
        $this->provisioner->apply($this->site(), static function (string $message): void {
        });
        // The account exists now, so the delete path validates it exactly like create().
        $this->accounts['example-com'] = 1001;
        $messages = [];

        $this->provisioner->remove('example.com', '8.6', 'example-com', true, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertTrue($this->runner->ran('/usr/sbin/userdel --remove example-com'));
        self::assertStringContainsString(
            'Deleted the site user "example-com" and its home directory.',
            implode("\n", $messages),
        );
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

    /**
     * `getent passwd <user>`: exit 2 when the account is unknown, exactly like
     * glibc, so LinuxUser creates or reuses accounts off the same signal as prod.
     *
     * @param array<int, string> $command
     */
    private function handleGetent(array $command): CommandResult
    {
        $user = $command[2] ?? '';
        $uid = $this->accounts[$user] ?? null;

        if ($uid === null) {
            return new CommandResult(2, '', '');
        }

        return new CommandResult(0, sprintf('%s:x:%d:%d::%s/home/%s:/bin/bash', $user, $uid, $uid, $this->root, $user));
    }

    private function userdelCount(): int
    {
        $count = 0;

        foreach ($this->runner->commands as $command) {
            if (($command[0] ?? '') === '/usr/sbin/userdel') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * php-fpm only trusts a pool when the version's binary is installed; a stub
     * is enough because every command goes through RecordingCommandRunner.
     */
    private function phpFpmStub(string $version): void
    {
        $path = $this->root . '/php-fpm' . $version;

        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0755);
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

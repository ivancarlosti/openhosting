<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Certificate\AcmeClient;
use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\Panel\PanelDomain;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PanelDomainTest extends TestCase
{
    private const DOMAIN = 'cp.example.com';

    private string $root;
    private string $certbot;
    private RecordingCommandRunner $runner;
    private CertificateStore $certificates;
    private PanelDomain $panel;
    private bool $trusted = false;
    private bool $nginxAcceptsConfiguration = true;
    private string $nginxVersion = '1.31.1';
    private string $nginxBuild = 'configure arguments: --with-http_v3_module --with-http_v2_module';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openhosting-panel-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/live', 0775, true);

        $this->certbot = $this->root . '/certbot';
        file_put_contents($this->certbot, "#!/bin/sh\nexit 0\n");
        chmod($this->certbot, 0755);

        $this->runner = new RecordingCommandRunner(function (array $command): CommandResult {
            return match ($command[0]) {
                '/usr/bin/openssl' => $this->handleOpenssl($command),
                PHP_BINARY => $this->handleNginx($command),
                $this->certbot => $this->handleCertbot($command),
                default => new CommandResult(0),
            };
        });

        $this->certificates = new CertificateStore(
            $this->runner,
            $this->root . '/ssl',
            $this->root . '/acme',
            '/usr/bin/openssl',
        );

        $this->panel = new PanelDomain(
            nginx: new Nginx($this->runner, PHP_BINARY),
            certificates: $this->certificates,
            acme: new AcmeClient(
                $this->runner,
                $this->certificates,
                $this->root . '/live',
                '/usr/local/bin/ohctl',
                $this->certbot,
            ),
            renderer: new VhostRenderer(dirname(__DIR__, 2) . '/resources/vhosts'),
            vhostDirectory: $this->root . '/sites-available',
            enabledDirectory: $this->root . '/sites-enabled',
            panelRoot: '/opt/openhosting/current/public',
            phpSocket: 'unix:/run/php/openhosting.sock',
            logDirectory: '/var/log/openhosting',
        );
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testWritesAndEnablesTheVhostWithASelfSignedPlaceholder(): void
    {
        $messages = [];

        $status = $this->panel->apply(self::DOMAIN, null, false, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertSame($this->root . '/sites-available/cp.example.com.conf', $status->vhostPath);
        self::assertFileExists($status->vhostPath);
        self::assertTrue($status->vhostEnabled);
        self::assertTrue($status->loaded);
        self::assertTrue($status->isActive());
        self::assertSame('self-signed', $status->certificateType);
        self::assertTrue($this->certificates->has(self::DOMAIN));
        self::assertTrue($this->runner->ran('-s reload'));
        self::assertNotNull($this->firstMessageContaining($messages, 'self-signed placeholder'));
    }

    public function testASelfSignedVhostListensForHttp3ButDoesNotAdvertiseIt(): void
    {
        $status = $this->panel->apply(self::DOMAIN, null, false, static function (string $message): void {
        });

        $vhost = (string) file_get_contents($status->vhostPath);

        self::assertStringContainsString('http3 on;', $vhost);
        self::assertStringContainsString('listen 443 quic;', $vhost);
        self::assertStringNotContainsString('add_header Alt-Svc', $vhost);
        self::assertDoesNotMatchRegularExpression('/^\s*listen[^;]*reuseport/m', $vhost);
    }

    public function testIssuesAndInstallsALetsEncryptCertificate(): void
    {
        $messages = [];

        $status = $this->panel->apply(self::DOMAIN, 'admin@example.com', true, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertSame('letsencrypt', $status->certificateType);
        self::assertTrue($status->isActive());
        self::assertSame('2027-03-01', $status->notAfter);

        $vhost = (string) file_get_contents($status->vhostPath);
        self::assertStringContainsString('add_header Alt-Svc', $vhost);
        self::assertStringContainsString('Strict-Transport-Security', $vhost);

        self::assertSame(
            (string) file_get_contents($this->root . '/live/cp.example.com/fullchain.pem'),
            (string) file_get_contents($this->certificates->certificatePath(self::DOMAIN)),
        );
        self::assertSame(0600, fileperms($this->certificates->keyPath(self::DOMAIN)) & 0777);

        $certbot = $this->runner->commandContaining('certonly');
        self::assertSame('admin@example.com', $certbot[array_search('--email', $certbot, true) + 1]);
        self::assertSame(
            '/usr/local/bin/ohctl panel:domain:sync-certificate --domain=cp.example.com',
            $certbot[array_search('--deploy-hook', $certbot, true) + 1],
        );

        self::assertNotNull($this->firstMessageContaining($messages, 'Requesting a Let\'s Encrypt certificate'));
        self::assertNotNull($this->firstMessageContaining($messages, 'Certificate installed'));
    }


    public function testRollsBackWhenNginxRejectsTheVhost(): void
    {
        $this->nginxAcceptsConfiguration = false;

        try {
            $this->panel->apply(self::DOMAIN, null, false, static function (string $message): void {
            });
            self::fail('A vhost nginx rejects must not stay published.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('nginx rejected the dashboard vhost', $exception->getMessage());
        }

        self::assertFileDoesNotExist($this->root . '/sites-available/cp.example.com.conf');
        self::assertFileDoesNotExist($this->root . '/sites-enabled/cp.example.com.conf');
    }

    public function testFallsBackToPlainTlsOnBuildsWithoutTheHttp3Module(): void
    {
        $this->nginxVersion = '1.24.0';
        $this->nginxBuild = 'configure arguments: --with-http_v2_module';

        $status = $this->panel->apply(self::DOMAIN, null, false, static function (string $message): void {
        });

        $vhost = (string) file_get_contents($status->vhostPath);

        self::assertStringNotContainsString('quic', $vhost);
        self::assertStringContainsString('http2 on;', $vhost);
        self::assertTrue($status->isActive());
    }

    public function testReapplyingKeepsASingleEnabledVhost(): void
    {
        $log = static function (string $message): void {
        };

        $first = $this->panel->apply(self::DOMAIN, null, false, $log);
        $firstContents = (string) file_get_contents($first->vhostPath);
        $second = $this->panel->apply(self::DOMAIN, null, false, $log);

        self::assertSame($firstContents, (string) file_get_contents($second->vhostPath));
        self::assertSame(['cp.example.com.conf'], array_values(array_filter(
            scandir($this->root . '/sites-enabled') ?: [],
            static fn (string $entry): bool => !in_array($entry, ['.', '..'], true),
        )));
        self::assertFileDoesNotExist($this->root . '/sites-available/cp.example.com.conf.tmp');
    }

    public function testRemoveDeletesTheVhostAndReloadsNginx(): void
    {
        $status = $this->panel->apply(self::DOMAIN, null, false, static function (string $message): void {
        });

        $this->panel->remove(self::DOMAIN);

        self::assertFileDoesNotExist($status->vhostPath);
        self::assertFileDoesNotExist($this->root . '/sites-enabled/cp.example.com.conf');
        self::assertDirectoryExists($this->root . '/sites-available');
        // The certificate is kept on purpose so a re-run does not re-issue it.
        self::assertTrue($this->certificates->has(self::DOMAIN));
    }

    public function testStatusOfAnUnknownDomainReportsNothing(): void
    {
        $status = $this->panel->status('other.example.com');

        self::assertFalse($status->vhostPresent);
        self::assertFalse($status->vhostEnabled);
        self::assertNull($status->certificateType);
        self::assertFalse($status->isActive());
    }

    public function testSyncCertificateInstallsARenewedLineageWithoutIssuing(): void
    {
        $this->panel->apply(self::DOMAIN, null, false, static function (string $message): void {
        });

        mkdir($this->root . '/live/cp.example.com', 0775, true);
        file_put_contents($this->root . '/live/cp.example.com/fullchain.pem', "RENEWED CHAIN\n");
        file_put_contents($this->root . '/live/cp.example.com/privkey.pem', "RENEWED KEY\n");
        $this->trusted = true;

        $status = $this->panel->syncCertificate(self::DOMAIN, static function (string $message): void {
        });

        self::assertSame('letsencrypt', $status->certificateType);
        self::assertSame("RENEWED CHAIN\n", (string) file_get_contents($this->certificates->certificatePath(self::DOMAIN)));
        self::assertStringContainsString(
            'add_header Alt-Svc',
            (string) file_get_contents($this->root . '/sites-available/cp.example.com.conf'),
        );
        self::assertFalse($this->runner->ran('certonly'));
    }


    /**
     * @param list<string> $command
     */
    private function handleOpenssl(array $command): CommandResult
    {
        if (($command[1] ?? '') === 'req') {
            file_put_contents($this->argument($command, '-keyout'), "PLACEHOLDER KEY\n");
            file_put_contents($this->argument($command, '-out'), "PLACEHOLDER CERT\n");

            return new CommandResult(0);
        }

        $issuer = $this->trusted ? "C = US, O = Let's Encrypt, CN = R11" : 'CN = cp.example.com';

        return new CommandResult(0, implode("\n", [
            'issuer=' . $issuer,
            'subject=CN = cp.example.com',
            'notAfter=Mar  1 12:00:00 2027 GMT',
        ]));
    }

    /**
     * @param list<string> $command
     */
    private function handleNginx(array $command): CommandResult
    {
        return match ($command[1] ?? '') {
            '-v' => new CommandResult(0, '', sprintf('nginx version: nginx/%s', $this->nginxVersion)),
            '-V' => new CommandResult(0, '', $this->nginxBuild),
            '-t' => $this->nginxAcceptsConfiguration
                ? new CommandResult(0, '', 'nginx: configuration file /etc/nginx/nginx.conf test is successful')
                : new CommandResult(1, '', 'nginx: [emerg] unknown directive "quic"'),
            '-s' => new CommandResult(0, '', 'signal process started'),
            '-T' => new CommandResult(0, $this->loadedConfiguration()),
            default => new CommandResult(0),
        };
    }

    /**
     * @param list<string> $command
     */
    private function handleCertbot(array $command): CommandResult
    {
        if (($command[1] ?? '') !== 'certonly') {
            return new CommandResult(0);
        }

        $directory = $this->root . '/live/' . $this->argument($command, '--domain');
        mkdir($directory, 0775, true);
        file_put_contents($directory . '/fullchain.pem', "LEAF CERTIFICATE\n");
        file_put_contents($directory . '/privkey.pem', "PRIVATE KEY\n");

        // From now on the certificate store holds a CA-signed certificate.
        $this->trusted = true;

        return new CommandResult(0, 'Successfully received certificate.');
    }

    /**
     * Stand-in for "nginx -T": everything nginx would have loaded from
     * sites-enabled, with the symlinks resolved.
     */
    private function loadedConfiguration(): string
    {
        $configuration = "# configuration file /etc/nginx/nginx.conf:\n";

        foreach (glob($this->root . '/sites-enabled/*.conf') ?: [] as $file) {
            $configuration .= (string) file_get_contents($file);
        }

        return $configuration;
    }

    /**
     * @param list<string> $command
     */
    private function argument(array $command, string $flag): string
    {
        $index = array_search($flag, $command, true);
        self::assertIsInt($index);

        return $command[$index + 1];
    }

    /**
     * @param list<string> $messages
     */
    private function firstMessageContaining(array $messages, string $needle): ?string
    {
        foreach ($messages as $message) {
            if (str_contains($message, $needle)) {
                return $message;
            }
        }

        return null;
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
            if ($entry !== '.' && $entry !== '..') {
                $this->delete($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

}

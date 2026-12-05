<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Certificate\AcmeClient;
use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AcmeClientTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openhosting-acme-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testRequestsTheCertificateThroughTheWebrootPlugin(): void
    {
        $runner = new RecordingCommandRunner();

        self::assertTrue($this->client($runner)->issue('cp.example.com')->successful());

        $command = $runner->commands[0];
        self::assertSame('/usr/bin/certbot', $command[0]);
        self::assertSame('certonly', $command[1]);
        self::assertContains('--webroot', $command);
        self::assertSame($this->root . '/acme', $this->argument($command, '--webroot-path'));
        self::assertSame('cp.example.com', $this->argument($command, '--domain'));
        self::assertSame('cp.example.com', $this->argument($command, '--cert-name'));
        self::assertContains('--non-interactive', $command);
        self::assertContains('--agree-tos', $command);
        self::assertContains('--register-unsafely-without-email', $command);
        self::assertSame(
            '/usr/local/bin/ohctl panel:domain:sync-certificate --domain=cp.example.com',
            $this->argument($command, '--deploy-hook'),
        );
    }

    public function testPassesTheAccountEmailAndDropsTheUnsafeRegistrationFlag(): void
    {
        $runner = new RecordingCommandRunner();

        $this->client($runner)->issue('cp.example.com', 'admin@example.com');

        $command = $runner->commands[0];
        self::assertSame('admin@example.com', $this->argument($command, '--email'));
        self::assertNotContains('--register-unsafely-without-email', $command);
    }

    public function testRejectsAnInvalidEmailBeforeCertbotIsStarted(): void
    {
        $runner = new RecordingCommandRunner();

        try {
            $this->client($runner)->issue('cp.example.com', 'not an email');
            self::fail('An invalid e-mail address must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Invalid e-mail address', $exception->getMessage());
        }

        self::assertSame([], $runner->commands);
    }

    public function testRejectsDomainInjectionBeforeCertbotIsStarted(): void
    {
        $runner = new RecordingCommandRunner();

        try {
            $this->client($runner)->issue("cp.example.com;rm -rf /\n{");
            self::fail('An invalid domain must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Invalid domain', $exception->getMessage());
        }

        self::assertSame([], $runner->commands);
    }

    public function testInstallsCertbotOnDemandWhenItIsMissing(): void
    {
        $runner = new RecordingCommandRunner();
        $client = $this->client($runner, $this->root . '/missing-certbot');

        self::assertFalse($client->isInstalled());
        self::assertTrue($client->installPackage()->successful());
        self::assertTrue($runner->ran('apt-get update'));
        self::assertTrue($runner->ran('install -y certbot'));
    }

    public function testReadsTheRenewedLineage(): void
    {
        mkdir($this->root . '/live/cp.example.com', 0775, true);
        file_put_contents($this->root . '/live/cp.example.com/fullchain.pem', "CHAIN\n");
        file_put_contents($this->root . '/live/cp.example.com/privkey.pem', "KEY\n");

        $material = $this->client(new RecordingCommandRunner())->readCertificate('cp.example.com');

        self::assertSame("CHAIN\n", $material['certificate']);
        self::assertSame("KEY\n", $material['key']);
    }

    public function testFailsClearlyWhenCertbotWroteNothing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fullchain');

        $this->client(new RecordingCommandRunner())->readCertificate('cp.example.com');
    }

    private function client(RecordingCommandRunner $runner, ?string $certbot = null): AcmeClient
    {
        return new AcmeClient(
            runner: $runner,
            certificates: new CertificateStore($runner, $this->root . '/ssl', $this->root . '/acme', '/usr/bin/openssl'),
            liveDirectory: $this->root . '/live',
            ohctl: '/usr/local/bin/ohctl',
            certbot: $certbot ?? '/usr/bin/certbot',
            aptGet: '/usr/bin/apt-get',
        );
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

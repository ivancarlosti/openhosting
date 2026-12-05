<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Certificate\CertificateStore;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;

final class CertificateStoreTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openhosting-certificates-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testBuildsDomainScopedPathsFromTheNormalisedDomain(): void
    {
        $store = $this->store();

        self::assertSame($this->root . '/ssl/cp.example.com.crt', $store->certificatePath('CP.Example.com'));
        self::assertSame($this->root . '/ssl/cp.example.com.key', $store->keyPath('cp.example.com'));
        self::assertSame($this->root . '/acme/.well-known/acme-challenge', $store->challengeDirectory());
        self::assertFalse($store->has('cp.example.com'));
    }

    public function testRejectsPathTraversalBeforeTouchingTheFilesystem(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store()->certificatePath('../../etc/shadow');
    }

    public function testWritesAOneDaySelfSignedPlaceholderWithTightPermissions(): void
    {
        $request = [];

        $store = $this->store(function (array $command) use (&$request): CommandResult {
            $request = $command;
            file_put_contents($this->argument($command, '-keyout'), 'PRIVATE KEY');
            file_put_contents($this->argument($command, '-out'), 'CERTIFICATE');

            return new CommandResult(0);
        });

        $store->createSelfSigned('cp.example.com');

        self::assertTrue($store->has('cp.example.com'));
        self::assertSame('req', $request[1]);
        self::assertSame('/CN=cp.example.com/O=OpenHosting placeholder', $this->argument($request, '-subj'));
        self::assertSame('1', $this->argument($request, '-days'));
        self::assertSame(0600, fileperms($store->keyPath('cp.example.com')) & 0777);
        self::assertSame(0644, fileperms($store->certificatePath('cp.example.com')) & 0777);
    }

    public function testInstallReplacesTheCertificateAtomicallyAndKeepsTheKeyPrivate(): void
    {
        $store = $this->store();
        $store->install('cp.example.com', "CHAIN\n", "KEY\n");

        self::assertSame("CHAIN\n", file_get_contents($store->certificatePath('cp.example.com')));
        self::assertSame("KEY\n", file_get_contents($store->keyPath('cp.example.com')));
        self::assertSame(0600, fileperms($store->keyPath('cp.example.com')) & 0777);
        self::assertSame(0644, fileperms($store->certificatePath('cp.example.com')) & 0777);
    }

    public function testASelfSignedCertificateIsReportedAsUntrusted(): void
    {
        $store = $this->store($this->openssl(
            "issuer=CN = cp.example.com\nsubject=CN = cp.example.com\nnotAfter=Mar  1 12:00:00 2027 GMT",
        ));
        $store->install('cp.example.com', 'CERT', 'KEY');

        $details = $store->inspect('cp.example.com');

        self::assertNotNull($details);
        self::assertFalse($details['trusted']);
        self::assertSame('2027-03-01', $details['not_after']);
        self::assertFalse($store->isTrusted('cp.example.com'));
    }

    public function testALetsEncryptCertificateIsTrusted(): void
    {
        $store = $this->store($this->openssl(
            "issuer=C = US, O = Let's Encrypt, CN = R11\nsubject=CN = cp.example.com\nnotAfter=Mar  1 12:00:00 2027 GMT",
        ));
        $store->install('cp.example.com', 'CERT', 'KEY');

        $details = $store->inspect('cp.example.com');

        self::assertNotNull($details);
        self::assertTrue($details['trusted']);
        self::assertSame("C = US, O = Let's Encrypt, CN = R11", $details['issuer']);
        self::assertTrue($store->isTrusted('cp.example.com'));
    }

    public function testInspectReturnsNullWithoutACertificateOrWhenOpensslFails(): void
    {
        self::assertNull($this->store()->inspect('cp.example.com'));

        $store = $this->store($this->openssl('unable to load certificate', 1));
        $store->install('cp.example.com', 'CERT', 'KEY');

        self::assertNull($store->inspect('cp.example.com'));
    }

    private function store(?callable $handler = null): CertificateStore
    {
        return new CertificateStore(
            new RecordingCommandRunner($handler),
            $this->root . '/ssl',
            $this->root . '/acme',
            '/usr/bin/openssl',
        );
    }

    /**
     * @return callable(list<string>): CommandResult
     */
    private function openssl(string $output, int $exitCode = 0): callable
    {
        return static fn (array $command): CommandResult => str_starts_with(implode(' ', $command), '/usr/bin/openssl x509')
            ? new CommandResult($exitCode, $output)
            : new CommandResult(0);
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

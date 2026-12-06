<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use InvalidArgumentException;
use OpenHosting\Site\LinuxUser;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LinuxUserTest extends TestCase
{
    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleKeyForTestsOnly1234567890 admin@example';

    private string $root;
    private RecordingCommandRunner $runner;
    private LinuxUser $users;

    /** @var array<string, array{uid: int, home: string, group: string}> */
    private array $accounts = [];

    /** @var list<string|null> */
    private array $inputs = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openhosting-users-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/home', 0775, true);

        $this->runner = new RecordingCommandRunner(function (array $command, ?string $input = null): CommandResult {
            $this->inputs[] = $input;

            return match ($command[0]) {
                '/usr/bin/getent' => $this->handleGetent($command),
                '/usr/bin/id' => $this->handleId($command),
                default => new CommandResult(0),
            };
        });

        $this->users = new LinuxUser($this->runner, homeBase: $this->root . '/home');
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testCreatesALockedUserWithItsOwnHomeAndNoPassword(): void
    {
        $messages = [];

        $created = $this->users->create('example-com', null, [], function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertTrue($created);
        self::assertTrue($this->runner->ran('--create-home'));
        self::assertContains($this->root . '/home/example-com', $this->runner->commandContaining('--home-dir'));
        self::assertTrue($this->runner->ran('--lock'));
        self::assertFalse($this->runner->ran('chpasswd'));
        self::assertSame([], array_filter($this->inputs, static fn (?string $input): bool => $input !== null));
        self::assertStringContainsString('has no password', implode("\n", $messages));
    }

    public function testSendsThePasswordOnStdinSoItNeverReachesArgv(): void
    {
        $this->users->create('example-com', 'correct horse battery staple', [], static function (string $message): void {
        });

        self::assertSame(['/usr/sbin/chpasswd'], $this->runner->commandContaining('chpasswd'));
        self::assertContains("example-com:correct horse battery staple\n", $this->inputs);

        foreach ($this->runner->commands as $command) {
            self::assertStringNotContainsString('battery', implode(' ', $command));
        }

        self::assertFalse($this->runner->ran('--lock'));
    }

    public function testReusesAnExistingSiteAccountAndSaysThatTheUidIsShared(): void
    {
        $this->defineAccount('example-com', 1001);
        $messages = [];

        $created = $this->users->create('example-com', null, [], function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertFalse($created);
        self::assertFalse($this->runner->ran('useradd'));
        self::assertStringContainsString('Reusing the existing site user', implode("\n", $messages));
        self::assertStringContainsString('shares one uid', implode("\n", $messages));
    }

    public function testRefusesAUserSystemAccount(): void
    {
        $this->defineAccount('example-com', 33);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('uid 33 belongs to a system account');

        $this->users->assertUsable('example-com');
    }

    public function testRefusesAnAccountWhoseHomeIsNotBelowTheHomeBase(): void
    {
        $this->defineAccount('example-com', 1001, '/var/www/example-com');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('its home is "/var/www/example-com"');

        $this->users->assertUsable('example-com');
    }

    public function testRefusesAnAccountWithAForeignPrimaryGroup(): void
    {
        $this->defineAccount('example-com', 1001, null, 'www-data');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('primary group is "www-data"');

        $this->users->assertUsable('example-com');
    }

    public function testRefusesAnAccountNameThatIsNotASiteUser(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->users->homeDirectory('root');
    }

    public function testCreatesTheHomeSkeletonAndHandsItToTheSiteUser(): void
    {
        $documentRoot = $this->users->createSkeleton('example-com', 'example.com', 'public');
        $home = $this->root . '/home/example-com';

        self::assertSame($home . '/htdocs/example.com/public', $documentRoot);
        self::assertDirectoryExists($documentRoot);
        self::assertDirectoryExists($home . '/logs');
        self::assertDirectoryExists($home . '/tmp');
        self::assertDirectoryExists($home . '/backups');
        self::assertSame(0700, fileperms($home) & 0777);
        self::assertTrue($this->runner->ran('chown -R example-com:example-com ' . $home));
    }

    public function testInstallsAnSshKeyOnceAndLocksTheFileDown(): void
    {
        $this->users->installSshKey('example-com', self::KEY);
        $this->users->installSshKey('example-com', self::KEY);

        $path = $this->root . '/home/example-com/.ssh/authorized_keys';

        self::assertFileExists($path);
        self::assertSame(1, substr_count((string) file_get_contents($path), 'AAAAC3Nza'));
        self::assertSame(0600, fileperms($path) & 0777);
    }

    public function testReadsKeysFromAFile(): void
    {
        $file = $this->root . '/key.pub';
        file_put_contents($file, "# laptop\n" . self::KEY . "\n");

        $this->users->installSshKey('example-com', $file);

        self::assertStringContainsString(
            'AAAAC3Nza',
            (string) file_get_contents($this->root . '/home/example-com/.ssh/authorized_keys'),
        );
    }

    public function testRefusesSomethingThatIsNotAnOpenSshPublicKey(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('valid OpenSSH public key');

        $this->users->installSshKey('example-com', 'not-a-key');
    }

    public function testDeletesTheAccountWithItsHomeOnlyWhenThatIsRequested(): void
    {
        $this->defineAccount('example-com', 1001);
        $messages = [];

        $this->users->remove('example-com', true, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertTrue($this->runner->ran('/usr/sbin/userdel --remove example-com'));
        self::assertSame(1, $this->userdelCount());
        self::assertStringContainsString('and its home directory', implode("\n", $messages));
    }

    public function testKeepsTheHomeDirectoryWhenItIsNotRequested(): void
    {
        $this->defineAccount('example-com', 1001);
        $messages = [];

        $this->users->remove('example-com', false, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertTrue($this->runner->ran('/usr/sbin/userdel example-com'));
        self::assertFalse($this->runner->ran('/usr/sbin/userdel --remove'));
        self::assertStringNotContainsString('home directory', implode("\n", $messages));
    }

    public function testDeletingAMissingAccountChangesNothing(): void
    {
        $messages = [];

        $this->users->remove('example-com', true, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        self::assertSame(0, $this->userdelCount());
        self::assertStringContainsString('nothing to delete', implode("\n", $messages));
    }

    public function testRefusesToDeleteAnAccountItWouldNotAdopt(): void
    {
        $this->defineAccount('root-like', 0);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('system account');

        $this->users->remove('root-like', true, static function (string $message): void {
        });
    }

    public function testWritesSiteMetadataAndDatabaseCredentialsForOhsite(): void
    {
        $metadata = ['domain' => 'example.com', 'site_user' => 'example-com', 'site_type' => 'php', 'http3' => true];

        $this->users->writeSiteMetadata('example-com', 'example.com', $metadata);
        $metaPath = $this->root . '/home/example-com/.openhosting/sites/example.com.json';

        self::assertFileExists($metaPath);
        self::assertSame($metadata, json_decode((string) file_get_contents($metaPath), true));

        $this->users->writeDatabaseCredentials('example-com', 'example_db', 'example_user', 'Secret-Password-123');
        $cnfPath = $this->root . '/home/example-com/.openhosting/databases/example_db.cnf';

        self::assertFileExists($cnfPath);
        $contents = (string) file_get_contents($cnfPath);
        self::assertStringContainsString('user=example_user', $contents);
        self::assertStringContainsString('password=Secret-Password-123', $contents);
        self::assertStringContainsString('database=example_db', $contents);

        $this->users->removeSiteMetadata('example-com', 'example.com');
        $this->users->removeDatabaseCredentials('example-com', 'example_db');

        self::assertFileDoesNotExist($metaPath);
        self::assertFileDoesNotExist($cnfPath);
    }

    public function testComputesTheOpenSshSha256Fingerprint(): void
    {
        self::assertSame(
            'SHA256:qwHfvcsDzmX/yEfvFjQFkJ2d11oBgwToUzpB0OQCbIA',
            LinuxUser::fingerprint('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleKeyMaterial operator@laptop'),
        );
        self::assertSame('', LinuxUser::fingerprint('not a key'));
    }

    #[DataProvider('publicKeys')]
    public function testRecognisesOpenSshPublicKeys(string $line, bool $expected): void
    {
        self::assertSame($expected, LinuxUser::isValidPublicKey($line));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function publicKeys(): iterable
    {
        yield 'ed25519 with a comment' => [self::KEY, true];
        yield 'rsa' => ['ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQ admin@example', true];
        yield 'ecdsa' => ['ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTY= admin@example', true];
        yield 'security key' => ['sk-ssh-ed25519@openssh.com AAAAGnNrLXNzaC1lZDI1NTE5QG9wZW5zc2guY29t admin@example', true];
        yield 'surrounding whitespace' => ['  ' . self::KEY . '  ', true];
        yield 'not a type at all' => ['just some text', false];
        yield 'missing the key material' => ['ssh-ed25519', false];
        yield 'a shell command smuggled into a key' => ['ssh-ed25519 $(rm -rf /) admin@example', false];
        yield 'empty' => ['', false];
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
     * @param array<int, string> $command
     */
    private function handleGetent(array $command): CommandResult
    {
        $user = $command[2] ?? '';
        $account = $this->accounts[$user] ?? null;

        if ($account === null) {
            return new CommandResult(2, '', '');
        }

        return new CommandResult(0, sprintf('%s:x:%d:%d::%s:/bin/bash', $user, $account['uid'], $account['uid'], $account['home']));
    }

    /**
     * @param array<int, string> $command
     */
    private function handleId(array $command): CommandResult
    {
        $user = $command[2] ?? '';

        return new CommandResult(0, ($this->accounts[$user]['group'] ?? $user) . "\n");
    }

    private function defineAccount(string $user, int $uid, ?string $home = null, ?string $group = null): void
    {
        $this->accounts[$user] = [
            'uid' => $uid,
            'home' => $home ?? $this->root . '/home/' . $user,
            'group' => $group ?? $user,
        ];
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

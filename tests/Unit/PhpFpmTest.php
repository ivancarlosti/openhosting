<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use InvalidArgumentException;
use OpenHosting\Site\PhpFpm;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PhpFpmTest extends TestCase
{
    private string $root;
    private string $binary;
    private RecordingCommandRunner $runner;
    private PhpFpm $fpm;
    private bool $phpFpmAcceptsTheConfiguration = true;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openhosting-fpm-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);

        $this->binary = $this->root . '/php-fpm8.6';
        file_put_contents($this->binary, "#!/bin/sh\nexit 0\n");
        chmod($this->binary, 0755);

        $this->runner = new RecordingCommandRunner(function (array $command): CommandResult {
            if ($command[0] === $this->binary) {
                return $this->phpFpmAcceptsTheConfiguration
                    ? new CommandResult(0, 'configuration test is successful')
                    : new CommandResult(78, '', 'ERROR: failed to load pool');
            }

            return new CommandResult(0);
        });

        $this->fpm = new PhpFpm(
            $this->runner,
            dirname(__DIR__, 2) . '/resources/fpm/pool.tpl',
            poolDirectoryPattern: $this->root . '/php/%s/fpm/pool.d',
            binaryPattern: $this->root . '/php-fpm%s',
        );
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testWritesAPoolThatRunsAsTheSiteUser(): void
    {
        $path = $this->writePool();

        self::assertSame($this->root . '/php/8.6/fpm/pool.d/example.com.conf', $path);
        self::assertSame(0644, fileperms($path) & 0777);

        $pool = (string) file_get_contents($path);

        self::assertStringContainsString('[example.com]', $pool);
        self::assertStringContainsString('user = example-com', $pool);
        self::assertStringContainsString('group = example-com', $pool);
        self::assertStringContainsString('listen = 127.0.0.1:9101', $pool);
        self::assertStringContainsString('chdir = /home/example-com/htdocs/example.com/public', $pool);
        self::assertStringContainsString('php_admin_value[open_basedir] = /home/example-com:/tmp:/usr/share/php', $pool);
        self::assertStringContainsString('php_admin_value[session.save_path] = /home/example-com/tmp', $pool);
        self::assertStringContainsString('php_admin_value[error_log] = /home/example-com/logs/php-error.log', $pool);
        self::assertStringNotContainsString('{{', $pool);
    }

    public function testTestsTheWholeConfigurationBeforeReloadingTheService(): void
    {
        $this->writePool();

        $test = $this->indexOf('php-fpm8.6 -t');
        $reload = $this->indexOf('systemctl reload php8.6-fpm');

        self::assertNotNull($test);
        self::assertNotNull($reload);
        self::assertLessThan($reload, $test);
    }

    public function testRemovesThePoolAgainWhenPhpFpmRejectsIt(): void
    {
        $this->phpFpmAcceptsTheConfiguration = false;

        try {
            $this->writePool();
            self::fail('A rejected pool must not be left on disk.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('php-fpm 8.6 rejected the pool for "example.com"', $exception->getMessage());
        }

        self::assertFileDoesNotExist($this->root . '/php/8.6/fpm/pool.d/example.com.conf');
        self::assertFalse($this->runner->ran('systemctl'));
    }

    public function testRejectsAPortOutsideTheUnprivilegedRange(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid PHP-FPM port 80');

        $this->fpm->write('8.6', 'example.com', 'example-com', '/home/example-com/htdocs/example.com/public', '/home/example-com', 80);
    }

    public function testRejectsAnUnsupportedPhpVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->fpm->write('8.7', 'example.com', 'example-com', '/home/example-com/htdocs/example.com/public', '/home/example-com', 9101);
    }

    public function testRemovingAPoolAlsoCleansUpTheDirectory(): void
    {
        $path = $this->writePool();

        $this->fpm->remove('8.6', 'example.com');

        self::assertFileDoesNotExist($path);
        self::assertSame(2, $this->countContaining('systemctl reload php8.6-fpm'));
    }

    private function writePool(): string
    {
        return $this->fpm->write(
            '8.6',
            'example.com',
            'example-com',
            '/home/example-com/htdocs/example.com/public',
            '/home/example-com',
            9101,
        );
    }

    private function indexOf(string $needle): ?int
    {
        foreach ($this->runner->commands as $index => $command) {
            if (str_contains(implode(' ', $command), $needle)) {
                return $index;
            }
        }

        return null;
    }

    private function countContaining(string $needle): int
    {
        $count = 0;

        foreach ($this->runner->commands as $command) {
            if (str_contains(implode(' ', $command), $needle)) {
                $count++;
            }
        }

        return $count;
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

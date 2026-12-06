<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Cron\CronManager;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CronManagerTest extends TestCase
{
    private PDO $pdo;
    private string $directory;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not installed.');
        }

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, domain TEXT, site_user TEXT)');
        $this->pdo->exec('CREATE TABLE cron_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, site_id INTEGER NULL, user_id INTEGER NULL, expression TEXT, command TEXT, description TEXT DEFAULT \'\', enabled INTEGER DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->pdo->exec('CREATE TABLE events (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT, severity TEXT, message TEXT, context TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->pdo->exec("INSERT INTO sites (id, domain, site_user) VALUES (1, 'example.com', 'example-com')");

        $this->directory = sys_get_temp_dir() . '/openhosting-cron-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            foreach (scandir($this->directory) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->directory . '/' . $entry);
                }
            }

            @rmdir($this->directory);
        }
    }

    public function testWritesAJobThatRunsAsTheSiteUser(): void
    {
        $manager = new CronManager($this->pdo, $this->directory);

        $job = $manager->add('example.com', '15 3 * * *', 'cd /home/example-com && ./backup.sh', 'nightly backup');

        self::assertSame('example.com', $job->siteDomain);
        self::assertSame('example-com', $job->siteUser);
        self::assertFileExists($job->filePath);
        $contents = (string) file_get_contents($job->filePath);
        self::assertStringContainsString('15 3 * * * example-com cd /home/example-com && ./backup.sh', $contents);
        self::assertStringContainsString('SHELL=/bin/bash', $contents);
        self::assertStringNotContainsString('root', $contents);
    }

    public function testListAndDeleteRemoveTheFile(): void
    {
        $manager = new CronManager($this->pdo, $this->directory);
        $job = $manager->add('example.com', '0 4 * * *', 'echo ok');

        self::assertCount(1, $manager->all('example.com'));

        $manager->delete($job->id);

        self::assertFileDoesNotExist($job->filePath);
        self::assertSame([], $manager->all());
    }

    public function testRejectsANonSiteAndAnInvalidExpression(): void
    {
        $manager = new CronManager($this->pdo, $this->directory);

        try {
            $manager->add('missing.example.com', '0 4 * * *', 'echo ok');
            self::fail('A cron job for an unknown site must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('No site', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $manager->add('example.com', '99 * * * *', 'echo ok');
    }

    public function testRejectsAMultilineCommand(): void
    {
        $manager = new CronManager($this->pdo, $this->directory);

        $this->expectException(RuntimeException::class);

        $manager->add('example.com', '0 4 * * *', "echo one\necho two");
    }
}

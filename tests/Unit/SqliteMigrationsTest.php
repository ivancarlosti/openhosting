<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Database\Connection;
use OpenHosting\Database\Migrator;
use OpenHosting\Panel\PanelConfig;
use OpenHosting\Site\SiteRepository;
use PHPUnit\Framework\TestCase;

/**
 * The panel metadata can live in SQLite (the CloudPanel-style default) while
 * hosted databases stay on MariaDB. These tests run the real SQLite migrations
 * and the repositories that use them.
 */
final class SqliteMigrationsTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/../../database/migrations/sqlite';

    public function testPanelSchemaMigratesAndRepositoriesWork(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not installed.');
        }

        $pdo = Connection::sqlite(':memory:');
        $migrator = new Migrator($pdo, self::DIRECTORY);

        self::assertSame(
            ['0001_initial.sql', '0002_site_fpm_port.sql', '0003_site_application.sql'],
            $migrator->pending(),
        );
        self::assertCount(3, $migrator->migrate());
        self::assertSame([], $migrator->pending());

        $sites = new SiteRepository($pdo);
        $sites->saveSite(
            'example.com',
            'example-com',
            'php',
            '8.5',
            9100,
            'public',
            true,
        );
        $sites->saveSite(
            'static.example.com',
            'static-example-com',
            'static',
            null,
            null,
            'public',
            false,
        );

        self::assertCount(2, $sites->all());
        self::assertSame('8.5', $sites->find('example.com')?->phpVersion);
        self::assertSame('static', $sites->find('static.example.com')?->siteType);
        self::assertSame([9100], $sites->usedPorts());

        $config = new PanelConfig($pdo);
        $config->set('panel.domain', 'cp.example.com');
        $config->set('panel.domain', 'cp2.example.com');

        self::assertSame('cp2.example.com', $config->domain());
    }
}

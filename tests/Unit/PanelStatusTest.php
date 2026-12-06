<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Panel\PanelStatus;
use OpenHosting\Support\Env;
use PHPUnit\Framework\TestCase;

final class PanelStatusTest extends TestCase
{
    public function testWithoutAConfigurationFileItStillDescribesItself(): void
    {
        $status = PanelStatus::fromEnv(null, null, '0.1.0');

        self::assertSame('0.1.0', $status->version);
        self::assertSame(PHP_VERSION, $status->phpVersion);
        self::assertFalse($status->configured);
        self::assertSame(PanelStatus::DATABASE_UNAVAILABLE, $status->database);
        self::assertFalse($status->databaseIsUp());
        self::assertSame('8443', $status->panelPort);
        self::assertSame('production', $status->environment);
        self::assertNotSame('', $status->hostname);
    }

    public function testItReadsThePanelPortAndEnvironmentFromTheConfiguration(): void
    {
        $env = Env::fromString("APP_ENV=staging\nOPENHOSTING_PANEL_PORT=9443\n");

        $status = PanelStatus::fromEnv($env, null, '0.1.0');

        self::assertTrue($status->configured);
        self::assertSame('9443', $status->panelPort);
        self::assertSame('staging', $status->environment);
        // Still unavailable: no connection was handed over.
        self::assertFalse($status->databaseIsUp());
    }

    public function testTheAddressPrefersTheConfiguredDomain(): void
    {
        $port = new PanelStatus('0.1.0', '8.5.0', 'panel.example.com', true, PanelStatus::DATABASE_OK, null, '8443');
        $domain = new PanelStatus('0.1.0', '8.5.0', 'panel.example.com', true, PanelStatus::DATABASE_OK, 'cp.example.com');

        self::assertSame('port 8443', $port->address());
        self::assertSame('cp.example.com', $domain->address());
    }

    public function testTheViewContextExposesSnakeCaseKeysWithoutTheHostname(): void
    {
        $status = new PanelStatus('0.1.0', '8.5.0', 'panel.example.com', true, PanelStatus::DATABASE_OK);

        $context = $status->toContext();

        self::assertSame('0.1.0', $context['version']);
        self::assertSame('8.5.0', $context['php_version']);
        self::assertSame('ok', $context['database']);
        self::assertSame('8443', $context['panel_port']);
        self::assertTrue($context['configured']);
    }
}

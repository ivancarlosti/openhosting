<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Nginx\VhostRenderer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VhostRendererTest extends TestCase
{
    private VhostRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new VhostRenderer(dirname(__DIR__, 2) . '/resources/vhosts');
    }

    public function testRendersPhpSiteWithHttp3EnabledByDefault(): void
    {
        $vhost = $this->renderer->renderPhpSite([
            'domain' => 'example.com',
            'siteUser' => 'example-com',
            'root' => '/home/example-com/htdocs/example.com/public',
            'phpVersion' => '8.6',
            'phpFpmPort' => 9001,
        ]);

        self::assertStringContainsString('http3 on;', $vhost);
        self::assertStringContainsString('http2 on;', $vhost);
        self::assertStringContainsString('listen 443 quic;', $vhost);
        self::assertStringContainsString('listen [::]:443 quic;', $vhost);
        self::assertStringContainsString('add_header Alt-Svc \'h3=":443"; ma=86400\' always;', $vhost);
        self::assertStringContainsString('server_name example.com;', $vhost);
        self::assertStringContainsString('fastcgi_pass 127.0.0.1:9001;', $vhost);
        self::assertStringContainsString('ssl_certificate /etc/openhosting/ssl/sites/example.com.crt;', $vhost);
        self::assertStringContainsString('/home/example-com/logs/example.com.error.log', $vhost);
    }

    public function testSiteVhostsNeverClaimReuseportBecauseThePanelOwnsIt(): void
    {
        $vhost = $this->renderer->renderPhpSite([
            'domain' => 'example.com',
            'siteUser' => 'example-com',
            'root' => '/home/example-com/htdocs/example.com/public',
        ]);

        self::assertDoesNotMatchRegularExpression('/^\s*listen[^;]*reuseport/m', $vhost);
    }

    public function testJsonHeaderPrefillsTheSiteWizard(): void
    {
        $vhost = $this->renderer->renderPhpSite([
            'domain' => 'example.com',
            'siteUser' => 'example-com',
            'root' => '/home/example-com/htdocs/example.com/public',
            'phpVersion' => '8.4',
            'rootDirectory' => 'public',
        ]);

        self::assertStringStartsWith(
            '#{"rootDirectory":"public","phpVersion":"8.4","http3":true}',
            $vhost,
        );
    }

    public function testHttp3CanBeDisabledForSitesWithoutATrustedCertificate(): void
    {
        $vhost = $this->renderer->renderPhpSite([
            'domain' => 'example.com',
            'siteUser' => 'example-com',
            'root' => '/home/example-com/htdocs/example.com/public',
            'http3' => false,
            'altSvc' => false,
        ]);

        self::assertStringContainsString('http3 off;', $vhost);
        self::assertStringNotContainsString('add_header Alt-Svc', $vhost);
        self::assertStringContainsString('trusted certificate', $vhost);
    }

    public function testDefaultsToPhp86WhichIsTheNewestSupportedVersion(): void
    {
        $vhost = $this->renderer->renderPhpSite([
            'domain' => 'example.com',
            'siteUser' => 'example-com',
            'root' => '/home/example-com/htdocs/example.com/public',
        ]);

        self::assertStringContainsString('"phpVersion":"8.6"', $vhost);
    }

    public function testRendersAStaticVhostWithoutPhp(): void
    {
        $vhost = $this->renderer->renderStaticSite([
            'domain' => 'static.example.com',
            'siteUser' => 'static-example-com',
            'root' => '/home/static-example-com/htdocs/static.example.com/public',
        ]);

        self::assertStringContainsString('try_files $uri $uri/ =404;', $vhost);
        self::assertStringNotContainsString('fastcgi_pass', $vhost);
        self::assertStringContainsString('location ^~ /.well-known/acme-challenge/', $vhost);
        self::assertStringContainsString('http3 on;', $vhost);
    }

    public function testRendersAProxyVhostWithWebsocketHeaders(): void
    {
        $vhost = $this->renderer->renderProxySite([
            'domain' => 'app.example.com',
            'siteUser' => 'app-example-com',
            'root' => '/home/app-example-com/htdocs/app.example.com/public',
            'appPort' => 3000,
            'siteType' => 'nodejs',
        ]);

        self::assertStringContainsString('proxy_pass http://127.0.0.1:3000;', $vhost);
        self::assertStringContainsString('proxy_set_header Upgrade $http_upgrade;', $vhost);
        self::assertStringContainsString('proxy_set_header Connection $connection_upgrade;', $vhost);
        self::assertStringContainsString('location ^~ /.well-known/acme-challenge/', $vhost);
        self::assertStringContainsString('"siteType":"nodejs"', $vhost);
    }

    public function testAProxyVhostRequiresAnUpstream(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('proxy target');

        $this->renderer->renderProxySite([
            'domain' => 'app.example.com',
            'siteUser' => 'app-example-com',
            'root' => '/tmp',
        ]);
    }

    public function testRejectsUnknownTemplates(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('was not found');

        $this->renderer->render('php/does-not-exist.tpl', []);
    }

    public function testRejectsTemplatesWithMissingVariables(): void
    {
        $directory = sys_get_temp_dir() . '/openhosting-vhosts-' . bin2hex(random_bytes(4));
        mkdir($directory, 0775, true);
        file_put_contents($directory . '/broken.tpl', "server_name {{server_name}};\nroot {{root}};\n");

        try {
            $renderer = new VhostRenderer($directory);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Missing template variable "root"');

            $renderer->render('broken.tpl', ['server_name' => 'example.com']);
        } finally {
            @unlink($directory . '/broken.tpl');
            @rmdir($directory);
        }
    }

    public function testEscapesNothingButRejectsInjectionThroughDomain(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->renderer->renderPhpSite([
            'domain' => "example.com;\n} server { listen 80;",
            'siteUser' => 'example-com',
            'root' => '/home/example-com/htdocs/example.com/public',
        ]);
    }
}

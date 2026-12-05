<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Nginx\VhostRenderer;
use PHPUnit\Framework\TestCase;

final class PanelVhostRendererTest extends TestCase
{
    private VhostRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new VhostRenderer(dirname(__DIR__, 2) . '/resources/vhosts');
    }

    public function testServesTheAcmeChallengeOnPlainHttpAndRedirectsEverythingElse(): void
    {
        $vhost = $this->render();

        self::assertStringContainsString("listen 80;\n    listen [::]:80;", $vhost);
        self::assertStringContainsString('location ^~ /.well-known/acme-challenge/ {', $vhost);
        self::assertStringContainsString('root /var/lib/openhosting/acme;', $vhost);
        self::assertStringContainsString('return 301 https://$host$request_uri;', $vhost);
    }

    public function testProxiesTheDashboardPhpPoolOnPort443WithHttp3(): void
    {
        $vhost = $this->render();

        self::assertStringContainsString('server_name cp.example.com;', $vhost);
        self::assertStringContainsString('listen 443 quic;', $vhost);
        self::assertStringContainsString('listen [::]:443 quic;', $vhost);
        self::assertStringContainsString('http2 on;', $vhost);
        self::assertStringContainsString('http3 on;', $vhost);
        self::assertStringContainsString('root /opt/openhosting/current/public;', $vhost);
        self::assertStringContainsString('fastcgi_pass unix:/run/php/openhosting.sock;', $vhost);
        self::assertStringContainsString('ssl_certificate /etc/openhosting/ssl/sites/cp.example.com.crt;', $vhost);
        self::assertStringContainsString('ssl_certificate_key /etc/openhosting/ssl/sites/cp.example.com.key;', $vhost);
    }

    public function testNeverClaimsReuseportBecauseThePanelDefaultServerOwnsIt(): void
    {
        self::assertDoesNotMatchRegularExpression('/^\s*listen[^;]*reuseport/m', $this->render());
    }

    public function testAdvertisesHttp3AndHstsOnlyWithATrustedCertificate(): void
    {
        $placeholder = $this->render();

        self::assertStringNotContainsString('add_header Alt-Svc', $placeholder);
        self::assertStringNotContainsString('Strict-Transport-Security', $placeholder);
        self::assertStringContainsString('once a trusted certificate is installed', $placeholder);

        $trusted = $this->render(['trustedCertificate' => true]);

        self::assertStringContainsString('add_header Alt-Svc \'h3=":443"; ma=86400\' always;', $trusted);
        self::assertStringContainsString('add_header Strict-Transport-Security "max-age=31536000" always;', $trusted);
    }

    public function testHttp3ListenersDisappearOnBuildsWithoutTheModule(): void
    {
        $vhost = $this->render(['http3' => false, 'trustedCertificate' => true]);

        // A build without a loaded http_v3 module rejects "listen ... quic" and
        // every "http3" directive, so both have to go - http2 must survive.
        self::assertStringNotContainsString('quic', $vhost);
        self::assertStringNotContainsString('http3 on;', $vhost);
        self::assertStringContainsString('http2 on;', $vhost);
        self::assertStringContainsString('HTTP/3 is disabled on this nginx build', $vhost);
        self::assertStringNotContainsString('add_header Alt-Svc', $vhost);
    }

    public function testUsesTheConfiguredCertificateStorePaths(): void
    {
        $vhost = $this->renderer->renderPanelDomain([
            'domain' => 'cp.example.com',
            'panelRoot' => '/srv/openhosting/public/',
            'certificate' => '/tmp/ssl/cp.crt',
            'certificateKey' => '/tmp/ssl/cp.key',
            'acmeWebroot' => '/tmp/acme/',
            'logDirectory' => '/tmp/logs/',
        ]);

        self::assertStringContainsString('root /srv/openhosting/public;', $vhost);
        self::assertStringContainsString('ssl_certificate /tmp/ssl/cp.crt;', $vhost);
        self::assertStringContainsString('ssl_certificate_key /tmp/ssl/cp.key;', $vhost);
        self::assertStringContainsString('root /tmp/acme;', $vhost);
        self::assertStringContainsString('access_log /tmp/logs/panel-access.log;', $vhost);
        self::assertStringContainsString('error_log /tmp/logs/panel-error.log warn;', $vhost);
    }

    public function testRejectsDomainInjectionThroughTheTemplateVariables(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->render(['domain' => "cp.example.com;\n} server { listen 80;"]);
    }

    /**
     * @param array<string, string|bool> $overrides
     */
    private function render(array $overrides = []): string
    {
        return $this->renderer->renderPanelDomain($overrides + [
            'domain' => 'cp.example.com',
            'panelRoot' => '/opt/openhosting/current/public',
            'certificate' => '/etc/openhosting/ssl/sites/cp.example.com.crt',
            'certificateKey' => '/etc/openhosting/ssl/sites/cp.example.com.key',
        ]);
    }
}

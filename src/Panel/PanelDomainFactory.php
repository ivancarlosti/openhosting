<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use OpenHosting\Certificate\AcmeClient;
use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;

/**
 * Wires the dashboard-domain service graph with production paths. Tests build
 * PanelDomain directly with a recording CommandRunner and temporary directories.
 */
final class PanelDomainFactory
{
    public static function create(?CommandRunner $runner = null): PanelDomain
    {
        $runner ??= new SymfonyCommandRunner();
        $certificates = new CertificateStore($runner);
        $nginx = new Nginx($runner);

        return new PanelDomain(
            nginx: $nginx,
            certificates: $certificates,
            acme: new AcmeClient($runner, $certificates),
            renderer: new VhostRenderer(dirname(__DIR__, 2) . '/resources/vhosts'),
            // nginx.org packages do not include sites-enabled; linking the vhost
            // into a directory nginx never reads serves nothing.
            enabledDirectory: $nginx->enabledVhostDirectory(),
        );
    }
}

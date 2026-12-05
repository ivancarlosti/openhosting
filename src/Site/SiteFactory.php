<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;

/**
 * Wires the site service graph with production paths. Tests build the parts
 * directly with a recording CommandRunner and temporary directories.
 */
final class SiteFactory
{
    public static function create(?CommandRunner $runner = null): SiteProvisioner
    {
        $runner ??= new SymfonyCommandRunner();
        $nginx = new Nginx($runner);

        return new SiteProvisioner(
            nginx: $nginx,
            renderer: new VhostRenderer(dirname(__DIR__, 2) . '/resources/vhosts'),
            users: new LinuxUser($runner),
            fpm: new PhpFpm($runner),
            certificates: new CertificateStore($runner),
            // nginx.org packages do not include sites-enabled; linking the vhost
            // into a directory nginx never reads serves nothing.
            enabledDirectory: $nginx->enabledVhostDirectory(),
        );
    }
}

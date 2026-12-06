<?php

declare(strict_types=1);

namespace OpenHosting\Console;

use OpenHosting\Console\Command\DbMigrateCommand;
use OpenHosting\Console\Command\PanelDomainRemoveCommand;
use OpenHosting\Console\Command\PanelDomainSetCommand;
use OpenHosting\Console\Command\PanelDomainShowCommand;
use OpenHosting\Console\Command\PanelDomainSyncCertificateCommand;
use OpenHosting\Console\Command\SiteAddPhpCommand;
use OpenHosting\Console\Command\SiteDeleteCommand;
use OpenHosting\Console\Command\SiteRenderCommand;
use OpenHosting\Console\Command\SiteResumeCommand;
use OpenHosting\Console\Command\SiteSuspendCommand;
use OpenHosting\Console\Command\SiteUpdatePhpCommand;
use OpenHosting\Console\Command\UserCreateCommand;
use Symfony\Component\Console\Application as ConsoleApplication;

/**
 * The privileged OpenHosting CLI. The panel user may only execute this binary
 * through sudo; every command validates its own arguments.
 */
final class Application extends ConsoleApplication
{
    public const VERSION = '0.1.0';

    public function __construct()
    {
        parent::__construct('ohctl', self::VERSION);

        $this->addCommands([
            new DbMigrateCommand(),
            new PanelDomainRemoveCommand(),
            new PanelDomainSetCommand(),
            new PanelDomainShowCommand(),
            new PanelDomainSyncCertificateCommand(),
            new SiteAddPhpCommand(),
            new SiteDeleteCommand(),
            new SiteRenderCommand(),
            new SiteResumeCommand(),
            new SiteSuspendCommand(),
            new SiteUpdatePhpCommand(),
            new UserCreateCommand(),
        ]);
    }
}

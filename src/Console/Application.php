<?php

declare(strict_types=1);

namespace OpenHosting\Console;

use OpenHosting\Console\Command\BackupRunCommand;
use OpenHosting\Console\Command\BackupTargetAddCommand;
use OpenHosting\Console\Command\BackupTargetDeleteCommand;
use OpenHosting\Console\Command\BackupTargetListCommand;
use OpenHosting\Console\Command\BackupTestCommand;
use OpenHosting\Console\Command\CronAddCommand;
use OpenHosting\Console\Command\CronDeleteCommand;
use OpenHosting\Console\Command\CronListCommand;
use OpenHosting\Console\Command\DbAddCommand;
use OpenHosting\Console\Command\DbBackupCommand;
use OpenHosting\Console\Command\DbCheckCommand;
use OpenHosting\Console\Command\DbDeleteCommand;
use OpenHosting\Console\Command\DbListCommand;
use OpenHosting\Console\Command\DbMigrateCommand;
use OpenHosting\Console\Command\DbPasswordCommand;
use OpenHosting\Console\Command\PanelDomainRemoveCommand;
use OpenHosting\Console\Command\PanelDomainSetCommand;
use OpenHosting\Console\Command\PanelDomainShowCommand;
use OpenHosting\Console\Command\PanelDomainSyncCertificateCommand;
use OpenHosting\Console\Command\SiteAddNodeJsCommand;
use OpenHosting\Console\Command\SiteAddPhpCommand;
use OpenHosting\Console\Command\SiteAddPythonCommand;
use OpenHosting\Console\Command\SiteAddReverseProxyCommand;
use OpenHosting\Console\Command\SiteAddStaticCommand;
use OpenHosting\Console\Command\SiteAddWordpressCommand;
use OpenHosting\Console\Command\SiteDeleteCommand;
use OpenHosting\Console\Command\SiteRenderCommand;
use OpenHosting\Console\Command\SiteResumeCommand;
use OpenHosting\Console\Command\SiteSslInstallCommand;
use OpenHosting\Console\Command\SiteSslShowCommand;
use OpenHosting\Console\Command\SiteSslSyncCertificateCommand;
use OpenHosting\Console\Command\SiteSuspendCommand;
use OpenHosting\Console\Command\SiteUpdateAppCommand;
use OpenHosting\Console\Command\SiteUpdatePhpCommand;
use OpenHosting\Console\Command\SiteVhostSaveCommand;
use OpenHosting\Console\Command\SiteVhostShowCommand;
use OpenHosting\Console\Command\SshKeyAddCommand;
use OpenHosting\Console\Command\SshKeyListCommand;
use OpenHosting\Console\Command\SshKeyRemoveCommand;
use OpenHosting\Console\Command\UserCreateCommand;
use OpenHosting\Console\Command\UserDeleteCommand;
use OpenHosting\Console\Command\UserListCommand;
use OpenHosting\Console\Command\UserPasswordCommand;
use OpenHosting\Console\Command\UserRoleCommand;
use OpenHosting\Console\Command\UserSiteAssignCommand;
use OpenHosting\Console\Command\UserSiteListCommand;
use OpenHosting\Console\Command\UserSiteRemoveCommand;
use OpenHosting\Console\Command\UserTotpDisableCommand;
use OpenHosting\Console\Command\UserTotpEnableCommand;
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
            new BackupRunCommand(),
            new BackupTargetAddCommand(),
            new BackupTargetDeleteCommand(),
            new BackupTargetListCommand(),
            new BackupTestCommand(),
            new CronAddCommand(),
            new CronDeleteCommand(),
            new CronListCommand(),
            new DbAddCommand(),
            new DbBackupCommand(),
            new DbCheckCommand(),
            new DbDeleteCommand(),
            new DbListCommand(),
            new DbMigrateCommand(),
            new DbPasswordCommand(),
            new PanelDomainRemoveCommand(),
            new PanelDomainSetCommand(),
            new PanelDomainShowCommand(),
            new PanelDomainSyncCertificateCommand(),
            new SiteAddNodeJsCommand(),
            new SiteAddPhpCommand(),
            new SiteAddPythonCommand(),
            new SiteAddReverseProxyCommand(),
            new SiteAddStaticCommand(),
            new SiteAddWordpressCommand(),
            new SiteDeleteCommand(),
            new SiteRenderCommand(),
            new SiteResumeCommand(),
            new SiteSslInstallCommand(),
            new SiteSslShowCommand(),
            new SiteSslSyncCertificateCommand(),
            new SiteSuspendCommand(),
            new SiteUpdateAppCommand(),
            new SiteUpdatePhpCommand(),
            new SiteVhostSaveCommand(),
            new SiteVhostShowCommand(),
            new SshKeyAddCommand(),
            new SshKeyListCommand(),
            new SshKeyRemoveCommand(),
            new UserCreateCommand(),
            new UserDeleteCommand(),
            new UserListCommand(),
            new UserPasswordCommand(),
            new UserRoleCommand(),
            new UserSiteAssignCommand(),
            new UserSiteListCommand(),
            new UserSiteRemoveCommand(),
            new UserTotpDisableCommand(),
            new UserTotpEnableCommand(),
        ]);
    }
}

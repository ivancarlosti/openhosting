<?php

declare(strict_types=1);

namespace OpenHosting\Ohsite;

use OpenHosting\Ohsite\Command\DbExportCommand;
use OpenHosting\Ohsite\Command\DbImportCommand;
use OpenHosting\Ohsite\Command\DbListCommand;
use OpenHosting\Ohsite\Command\LogShowCommand;
use OpenHosting\Ohsite\Command\SiteInfoCommand;
use Symfony\Component\Console\Application as ConsoleApplication;

/**
 * The restricted companion CLI for a site's Linux account.
 *
 * It never reads the panel database and never runs through sudo. It works only
 * with metadata and database credentials that `ohctl` wrote under the account's
 * own home, so one site user cannot see another site.
 */
final class Application extends ConsoleApplication
{
    public function __construct()
    {
        parent::__construct('ohsite', '0.1.0');

        $this->addCommands([
            new DbExportCommand(),
            new DbImportCommand(),
            new DbListCommand(),
            new LogShowCommand(),
            new SiteInfoCommand(),
        ]);
    }
}

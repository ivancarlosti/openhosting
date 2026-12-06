<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteType;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'site:add:nodejs', description: 'Add a Node.js site supervised by systemd and proxied by nginx')]
final class SiteAddNodeJsCommand extends AbstractAddApplicationCommand
{
    protected function configure(): void
    {
        $this->addApplicationOptions();
    }

    protected function siteType(): string
    {
        return SiteType::NODEJS;
    }

    protected function defaultCommand(): string
    {
        return '/usr/bin/node index.js';
    }
}

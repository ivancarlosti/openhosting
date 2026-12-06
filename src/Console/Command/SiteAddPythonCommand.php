<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteType;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'site:add:python', description: 'Add a Python site supervised by systemd and proxied by nginx')]
final class SiteAddPythonCommand extends AbstractAddApplicationCommand
{
    protected function configure(): void
    {
        $this->addApplicationOptions();
    }

    protected function siteType(): string
    {
        return SiteType::PYTHON;
    }

    protected function defaultCommand(): string
    {
        return '/usr/bin/python3 app.py';
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'site:vhost:show', description: 'Print the nginx vhost of a site')]
final class SiteVhostShowCommand extends AbstractSiteCommand
{
    protected function configure(): void
    {
        $this->addSiteOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);
            $output->write(SiteFactory::create()->vhostContents($site->domain));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            if ($output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln($exception->getMessage());
            } else {
                $output->writeln($exception->getMessage());
            }

            return Command::FAILURE;
        }
    }
}

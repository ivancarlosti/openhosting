<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteSummary;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'site:suspend',
    description: 'Stop serving a site by disabling its vhost, keeping the files and the pool',
)]
final class SiteSuspendCommand extends AbstractSiteCommand
{
    protected function configure(): void
    {
        $this->addSiteOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);

            $io->section(sprintf('Suspending %s', $site->domain));

            SiteFactory::create()->suspend($site->domain, $this->logger($io));

            // The row is written after the system changed: the other order would
            // claim a suspension that a rejected nginx test refused.
            $repository->setStatus($site->domain, SiteSummary::STATUS_SUSPENDED);
            $repository->recordEvent(
                'site.suspend',
                sprintf('Site %s suspended', $site->domain),
                ['domain' => $site->domain, 'site_user' => $site->siteUser],
            );

            $io->success(sprintf('%s is no longer served; "ohctl site:resume" brings it back.', $site->domain));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

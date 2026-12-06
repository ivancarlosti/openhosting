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
    name: 'site:resume',
    description: 'Serve a suspended site again by re-enabling its vhost',
)]
final class SiteResumeCommand extends AbstractSiteCommand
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

            $io->section(sprintf('Resuming %s', $site->domain));

            SiteFactory::create()->resume($site->domain, $this->logger($io));

            $repository->setStatus($site->domain, SiteSummary::STATUS_ACTIVE);
            $repository->recordEvent(
                'site.resume',
                sprintf('Site %s resumed', $site->domain),
                ['domain' => $site->domain, 'site_user' => $site->siteUser],
            );

            $io->success(sprintf('%s is served again at %s', $site->domain, $site->url()));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

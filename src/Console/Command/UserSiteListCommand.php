<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'user:site:list', description: 'List the sites assigned to a site-manager')]
final class UserSiteListCommand extends AbstractUserSiteCommand
{
    protected function configure(): void
    {
        $this->addUserSiteOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $context = $this->context($input);
            $sites = $context['sites']->allForUser($context['user']->id);

            if ($sites === []) {
                $io->note(sprintf('%s has no assigned sites.', $context['user']->username));

                return Command::SUCCESS;
            }

            $rows = [];

            foreach ($sites as $site) {
                $rows[] = [$site->domain, $site->siteType, $site->siteUser, $site->status];
            }

            $io->table(['Domain', 'Type', 'Site user', 'Status'], $rows);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

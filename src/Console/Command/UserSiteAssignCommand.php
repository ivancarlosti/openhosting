<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'user:site:assign', description: 'Allow a site-manager to manage a site')]
final class UserSiteAssignCommand extends AbstractUserSiteCommand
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
            $domain = $this->domain($input);
            $context['sites']->assignUser($context['user']->id, $domain);
            $io->success(sprintf('%s may now manage %s.', $context['user']->username, $domain));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Cron\CronManager;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'cron:list', description: 'List the managed site cron jobs')]
final class CronListCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Only show one site')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $envFile = $input->getOption('env-file');
            $manager = CronManager::open(is_string($envFile) ? $envFile : null);

            if ($manager === null) {
                throw new RuntimeException('The panel database is not reachable; run "ohctl db:check".');
            }

            $domain = $input->getOption('domain');
            $jobs = $manager->all(is_string($domain) && trim($domain) !== '' ? trim($domain) : null);

            if ($jobs === []) {
                $io->note('No cron jobs exist; add one with "ohctl cron:add".');

                return Command::SUCCESS;
            }

            $rows = [];

            foreach ($jobs as $job) {
                $rows[] = [
                    (string) $job->id,
                    $job->siteDomain ?? '(no site)',
                    $job->expression,
                    $job->command,
                    $job->enabled ? 'enabled' : 'disabled',
                ];
            }

            $io->table(['ID', 'Site', 'Schedule', 'Command', 'State'], $rows);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

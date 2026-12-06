<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Backup\BackupManager;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'backup:target:list', description: 'List rclone backup targets')]
final class BackupTargetListCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $envFile = $input->getOption('env-file');
            $manager = BackupManager::open(is_string($envFile) ? $envFile : null);

            if ($manager === null) {
                throw new RuntimeException('The panel database is not reachable; run "ohctl db:check".');
            }

            $rows = [];

            foreach ($manager->targets() as $target) {
                $rows[] = [
                    $target->name,
                    $target->provider,
                    $target->destination(),
                    $target->schedule,
                    $target->retentionDays . 'd',
                    $target->enabled ? 'enabled' : 'disabled',
                ];
            }

            if ($rows === []) {
                $io->note('No backup targets exist; add one with "ohctl backup:target:add".');

                return Command::SUCCESS;
            }

            $io->table(['Name', 'Provider', 'Destination', 'Schedule', 'Retention', 'State'], $rows);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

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

#[AsCommand(name: 'backup:target:delete', description: 'Delete an rclone backup target')]
final class BackupTargetDeleteCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Target name')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $name = $input->getOption('name');

            if (!is_string($name) || trim($name) === '') {
                throw new RuntimeException('The --name option is required.');
            }

            $envFile = $input->getOption('env-file');
            $manager = BackupManager::open(is_string($envFile) ? $envFile : null);

            if ($manager === null) {
                throw new RuntimeException('The panel database is not reachable; run "ohctl db:check".');
            }

            if ($manager->findTarget(trim($name)) === null) {
                throw new RuntimeException(sprintf('No backup target named "%s" exists.', $name));
            }

            if ($input->getOption('force') !== true && !$io->confirm(sprintf('Delete the backup target %s? Archives already uploaded are kept.', $name), false)) {
                $io->writeln('Nothing was deleted.');

                return Command::SUCCESS;
            }

            $manager->deleteTarget(trim($name));
            $io->success(sprintf('Backup target %s deleted.', $name));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

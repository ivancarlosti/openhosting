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

#[AsCommand(name: 'backup:test', description: 'Verify that every rclone target is reachable')]
final class BackupTestCommand extends Command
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

            $targets = $manager->targets();

            if ($targets === []) {
                throw new RuntimeException('No backup target exists; add one with "ohctl backup:target:add".');
            }

            $rows = [];
            $failed = 0;

            foreach ($targets as $target) {
                $result = $manager->testTarget($target);

                if (!$result->successful()) {
                    ++$failed;
                }

                $rows[] = [
                    $target->name,
                    $target->destination(),
                    $result->successful() ? 'ok' : 'failed',
                    $result->successful() ? '' : $result->describe(),
                ];
            }

            $io->table(['Target', 'Destination', 'Status', 'Detail'], $rows);

            if ($failed > 0) {
                $io->error(sprintf('%d of %d targets are not reachable.', $failed, count($targets)));

                return Command::FAILURE;
            }

            $io->success('Every backup target is reachable.');

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

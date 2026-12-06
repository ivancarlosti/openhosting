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

#[AsCommand(name: 'backup:run', description: 'Upload site backups to every enabled rclone target')]
final class BackupRunCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Back up one site instead of every site')
            ->addOption('scheduled', null, InputOption::VALUE_NONE, 'Only run targets whose cron schedule matches now')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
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

            $site = $input->getOption('site');
            $results = $manager->run(
                is_string($site) && trim($site) !== '' ? trim($site) : null,
                $input->getOption('scheduled') === true,
            );

            if ($results === []) {
                $io->note('No enabled backup target matched; nothing was uploaded.');

                return Command::SUCCESS;
            }

            $rows = [];
            $failed = 0;

            foreach ($results as $result) {
                if (!$result->success) {
                    ++$failed;
                }

                $rows[] = [
                    $result->target,
                    $result->domain,
                    $result->success ? 'ok' : 'failed',
                    $result->success ? number_format($result->sizeBytes / 1024, 1) . ' KiB' : '-',
                    $result->message,
                ];
            }

            $io->table(['Target', 'Site', 'Status', 'Size', 'Detail'], $rows);

            if ($failed > 0) {
                $io->error(sprintf('%d of %d backups failed.', $failed, count($results)));

                return Command::FAILURE;
            }

            $io->success(sprintf('%d backup(s) uploaded.', count($results)));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

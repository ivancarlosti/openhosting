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

#[AsCommand(name: 'db:backup', description: 'Write local logical dumps of the managed databases')]
final class DbBackupCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('all', null, InputOption::VALUE_NONE, 'Dump every managed database')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Dump only the databases of one site')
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

            $domain = $input->getOption('domain');
            $written = $manager->dumpDatabases(
                is_string($domain) && trim($domain) !== '' ? trim($domain) : null,
            );

            if ($written === []) {
                $io->note('No managed database exists to dump.');

                return Command::SUCCESS;
            }

            foreach ($written as $path) {
                $io->writeln('  ' . $path);
            }

            $io->success(sprintf('%d database dump(s) written.', count($written)));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Database\Connection;
use OpenHosting\Database\Migrator;
use OpenHosting\Support\Env;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'db:migrate', description: 'Apply pending database migrations')]
final class DbMigrateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('force', null, InputOption::VALUE_NONE, 'Apply the pending migrations (without it only a plan is printed)')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file')
            ->addOption('migrations', null, InputOption::VALUE_REQUIRED, 'Directory containing .sql migrations');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $migrations = $input->getOption('migrations');

        try {
            $envFile = $input->getOption('env-file');
            $env = Env::locate(is_string($envFile) ? $envFile : null);
            $engine = strtolower($env->get('PANEL_DB_ENGINE', Connection::PANEL_ENGINE_MARIADB) ?? Connection::PANEL_ENGINE_MARIADB);
            $directory = is_string($migrations)
                ? $migrations
                : dirname(__DIR__, 3) . '/database/migrations' . ($engine === Connection::PANEL_ENGINE_SQLITE ? '/sqlite' : '');
            $pdo = Connection::panel($env);
            $migrator = new Migrator($pdo, $directory);

            $pending = $migrator->pending();

            if ($pending === []) {
                $io->success('Database schema is up to date.');

                return Command::SUCCESS;
            }

            if ($input->getOption('force') !== true) {
                $io->section('Pending migrations');
                $io->listing($pending);
                $io->note('Re-run with --force to apply them.');

                return Command::SUCCESS;
            }

            $executed = $migrator->migrate();

            $io->success(sprintf('Applied %d migration(s): %s', count($executed), implode(', ', $executed)));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

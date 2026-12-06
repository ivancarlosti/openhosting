<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Database\Connection;
use OpenHosting\Support\Env;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * One question the panel and the operator both ask when a page says the
 * database is unavailable: can the panel account really read the schema it was
 * migrated with? `/health` reports the same thing over HTTP; this command is the
 * SSH answer and names the file that has to be fixed.
 */
#[AsCommand(name: 'db:check', description: 'Check the panel database connection and schema')]
final class DbCheckCommand extends Command
{
    private const REQUIRED_TABLES = ['users', 'sites', 'sessions', 'settings', 'schema_migrations'];

    protected function configure(): void
    {
        $this->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $envFile = $input->getOption('env-file');

        try {
            $env = Env::locate(is_string($envFile) ? $envFile : null);
        } catch (Throwable $exception) {
            $io->error(sprintf('Cannot read the panel configuration: %s', $exception->getMessage()));

            return Command::FAILURE;
        }

        try {
            $pdo = Connection::panel($env);
            $version = Connection::serverDescription($pdo);
        } catch (Throwable $exception) {
            $io->error(sprintf(
                'The panel cannot reach MariaDB: %s. Check DB_HOST, DB_USERNAME and DB_PASSWORD in %s, and the grants in /etc/openhosting/secrets/db-panel.cnf.',
                $exception->getMessage(),
                $envFile !== null && $envFile !== '' ? $envFile : '/opt/openhosting/shared/.env',
            ));

            return Command::FAILURE;
        }

        $missing = [];
        $sqlite = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';

        foreach (self::REQUIRED_TABLES as $table) {
            $statement = $pdo->prepare($sqlite
                ? "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :table"
                : 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table');
            $statement->execute(['table' => $table]);

            if ((int) $statement->fetchColumn() === 0) {
                $missing[] = $table;
            }
        }

        $engine = strtolower($env->get('PANEL_DB_ENGINE', Connection::PANEL_ENGINE_MARIADB) ?? Connection::PANEL_ENGINE_MARIADB);

        $io->table(['Setting', 'Value'], [
            ['Server', $version],
            ['Panel engine', $engine],
            ['Database', $engine === Connection::PANEL_ENGINE_SQLITE
                ? ($env->get('PANEL_DB_PATH', '(unset)') ?? '(unset)')
                : ($env->get('DB_DATABASE', '(unset)') ?? '(unset)')],
            ['Host', $engine === Connection::PANEL_ENGINE_SQLITE ? 'local file' : ($env->get('DB_HOST', '127.0.0.1') ?? '127.0.0.1')],
            ['Schema', $missing === [] ? 'up to date' : 'missing: ' . implode(', ', $missing)],
        ]);

        if ($missing !== []) {
            $io->error('The panel database is reachable but the schema is incomplete; run "ohctl db:migrate --force".');

            return Command::FAILURE;
        }

        $io->success('The panel database is reachable and its schema is present.');

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Database\DatabaseManager;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'db:list', description: 'List the databases OpenHosting manages')]
final class DbListCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Only show databases of one site')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $manager = $this->manager($input);
            $domain = $input->getOption('domain');
            $databases = $manager->all(is_string($domain) && trim($domain) !== '' ? trim($domain) : null);

            if ($databases === []) {
                $io->note('No OpenHosting databases exist yet; add one with "ohctl db:add --domain=<site>".');

                return Command::SUCCESS;
            }

            $rows = [];

            foreach ($databases as $database) {
                $rows[] = [
                    $database->name,
                    $database->siteDomain ?? '(unattached)',
                    $database->username ?? '(no user)',
                ];
            }

            $io->table(['Database', 'Site', 'User'], $rows);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function manager(InputInterface $input): DatabaseManager
    {
        $envFile = $input->getOption('env-file');
        $manager = DatabaseManager::open(is_string($envFile) ? $envFile : null);

        if ($manager === null) {
            throw new RuntimeException('The panel database is not reachable; run "ohctl db:check" and fix /opt/openhosting/shared/.env.');
        }

        return $manager;
    }
}

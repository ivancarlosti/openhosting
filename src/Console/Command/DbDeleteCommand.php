<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use InvalidArgumentException;
use OpenHosting\Database\DatabaseManager;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'db:delete', description: 'Drop a database and the accounts OpenHosting created for it')]
final class DbDeleteCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Database name')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $name = DomainValidator::assertDatabaseName($this->required($input, 'name'));
            $envFile = $input->getOption('env-file');
            $manager = DatabaseManager::open(is_string($envFile) ? $envFile : null);

            if ($manager === null) {
                throw new RuntimeException('The panel database is not reachable; run "ohctl db:check" and fix /opt/openhosting/shared/.env.');
            }

            $database = $manager->find($name);

            if ($database === null) {
                throw new RuntimeException(sprintf('No OpenHosting database named "%s" exists.', $name));
            }

            if ($input->getOption('force') !== true && !$io->confirm(sprintf('Drop the database %s and its users? This cannot be undone.', $name), false)) {
                $io->writeln('Nothing was deleted.');

                return Command::SUCCESS;
            }

            $manager->delete($name);
            $manager->recordEvent('database.delete', sprintf('Database %s dropped', $name), [
                'database' => $name,
                'domain' => $database->siteDomain,
            ]);

            $io->success(sprintf('Database %s and its OpenHosting accounts were dropped.', $name));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function required(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }
}

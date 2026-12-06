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

#[AsCommand(name: 'db:password', description: 'Show the stored password of a database user')]
final class DbPasswordCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Database name')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Database user')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $name = DomainValidator::assertDatabaseName($this->required($input, 'name'));
            $user = DomainValidator::assertDatabaseName($this->required($input, 'user'));
            $envFile = $input->getOption('env-file');
            $manager = DatabaseManager::open(is_string($envFile) ? $envFile : null);

            if ($manager === null) {
                throw new RuntimeException('The panel database is not reachable; run "ohctl db:check" and fix /opt/openhosting/shared/.env.');
            }

            $password = $manager->password($name, $user);
            $io->table(['Setting', 'Value'], [
                ['Database', $name],
                ['User', $user],
                ['Password', $password],
            ]);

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

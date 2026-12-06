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

#[AsCommand(name: 'db:add', description: 'Create a MariaDB database and user for a site')]
final class DbAddCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site the database belongs to')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Database name (default: derived from the domain)')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Database user (default: the database name)')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Database password (visible in "ps"; prefer --password-stdin)')
            ->addOption('password-stdin', null, InputOption::VALUE_NONE, 'Read the database password from stdin')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $domain = DomainValidator::assertDomain($this->required($input, 'domain'));
            $name = $this->optional($input, 'name');
            $user = $this->optional($input, 'user');
            $password = $this->password($input);

            $envFile = $input->getOption('env-file');
            $manager = DatabaseManager::open(is_string($envFile) ? $envFile : null);

            if ($manager === null) {
                throw new RuntimeException('The panel database is not reachable; run "ohctl db:check" and fix /opt/openhosting/shared/.env.');
            }

            $credentials = $manager->create($domain, $name, $user, $password);
            $manager->recordEvent('database.add', sprintf('Database %s created for %s', $credentials->name, $domain), [
                'domain' => $domain,
                'database' => $credentials->name,
                'username' => $credentials->username,
            ]);

            $io->success(sprintf('Database %s created for %s.', $credentials->name, $domain));
            $io->table(['Setting', 'Value'], [
                ['Database', $credentials->name],
                ['User', $credentials->username],
                ['Password', $credentials->password],
                ['Hosts', implode(', ', $credentials->hosts)],
                ['DSN', sprintf('mysql:host=127.0.0.1;dbname=%s', $credentials->name)],
            ]);
            $io->warning('Copy the password now: it is stored encrypted and can be revealed with "ohctl db:password".');

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function password(InputInterface $input): ?string
    {
        $value = $input->getOption('password');
        $fromStdin = $input->getOption('password-stdin') === true;

        if ($fromStdin && is_string($value) && $value !== '') {
            throw new InvalidArgumentException('Use either --password or --password-stdin, not both.');
        }

        if ($fromStdin) {
            $contents = stream_get_contents(STDIN);

            if ($contents === false) {
                throw new InvalidArgumentException('Unable to read the database password from stdin.');
            }

            return DatabaseManager::assertPassword(rtrim($contents, "\r\n"));
        }

        if (!is_string($value) || $value === '') {
            return null;
        }

        return DatabaseManager::assertPassword($value);
    }

    private function required(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    private function optional(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

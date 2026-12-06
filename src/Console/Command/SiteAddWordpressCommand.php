<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use InvalidArgumentException;
use OpenHosting\Database\DatabaseManager;
use OpenHosting\Site\PortAllocator;
use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteType;
use OpenHosting\Support\DomainValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:add:wordpress', description: 'Add a WordPress-ready PHP site, optionally with its database')]
final class SiteAddWordpressCommand extends AbstractAddSiteCommand
{
    protected function configure(): void
    {
        $this->addCommonOptions()
            ->addOption('php', null, InputOption::VALUE_REQUIRED, sprintf('PHP version (default: %s)', DomainValidator::DEFAULT_PHP))
            ->addOption('php-fpm-port', null, InputOption::VALUE_REQUIRED, 'Loopback port of the site pool (default: first free in 9100-9199)')
            ->addOption('database', null, InputOption::VALUE_NONE, 'Also create a MariaDB database and user for WordPress')
            ->addOption('db-name', null, InputOption::VALUE_REQUIRED, 'Database name (default: derived from the domain)')
            ->addOption('db-user', null, InputOption::VALUE_REQUIRED, 'Database user (default: the database name)')
            ->addOption('db-password', null, InputOption::VALUE_REQUIRED, 'Database password (default: generated)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $values = $this->commonValues($input);
            $phpVersion = DomainValidator::assertPhpVersion($this->stringOrDefault($input, 'php', DomainValidator::DEFAULT_PHP));
            $repository = $this->ensureRepository($input, $io);
            $allocator = new PortAllocator();
            $port = $this->port($input, $allocator, $repository?->usedPorts() ?? []);

            $io->section(sprintf('Adding the WordPress site %s', $values['domain']));

            $status = SiteFactory::create()->apply($values + [
                'siteType' => SiteType::WORDPRESS,
                'phpVersion' => $phpVersion,
                'phpFpmPort' => $port,
            ], static function (string $message) use ($io): void {
                $io->writeln('  ' . $message);
            });

            if ($repository !== null) {
                $this->persist($repository, $status);
            }

            $this->report($io, $status, $values['password'] !== null || $values['sshKeys'] !== []);

            if ($input->getOption('database') === true) {
                $this->createDatabase($input, $io, $values['domain'], $repository !== null);
            }

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return $this->fail($io, $exception);
        }
    }

    private function createDatabase(InputInterface $input, SymfonyStyle $io, string $domain, bool $hasRepository): void
    {
        if (!$hasRepository) {
            $io->warning('The site row could not be stored, so no database was created; fix the panel database and run "ohctl db:add".');

            return;
        }

        $envFile = $input->getOption('env-file');
        $manager = DatabaseManager::open(is_string($envFile) ? $envFile : null);

        if ($manager === null) {
            $io->warning('The panel database is not reachable, so no database was created; run "ohctl db:add" later.');

            return;
        }

        $password = $input->getOption('db-password');
        $credentials = $manager->create(
            $domain,
            is_string($input->getOption('db-name')) ? (string) $input->getOption('db-name') : null,
            is_string($input->getOption('db-user')) ? (string) $input->getOption('db-user') : null,
            is_string($password) && $password !== '' ? DatabaseManager::assertPassword($password) : null,
        );
        $manager->recordEvent('database.add', sprintf('Database %s created for %s', $credentials->name, $domain), [
            'domain' => $domain,
            'database' => $credentials->name,
        ]);

        $io->table(['Database setting', 'Value'], [
            ['Database', $credentials->name],
            ['User', $credentials->username],
            ['Password', $credentials->password],
            ['Hosts', implode(', ', $credentials->hosts)],
        ]);
        $io->warning('Copy the database password now; it is stored encrypted and can be revealed with "ohctl db:password".');
    }

    /**
     * @param list<int> $reserved
     */
    private function port(InputInterface $input, PortAllocator $allocator, array $reserved): int
    {
        $value = $input->getOption('php-fpm-port');

        if ($value === null || $value === '') {
            return $allocator->allocate($reserved);
        }

        if (!is_string($value) || !ctype_digit($value)) {
            throw new InvalidArgumentException('The --php-fpm-port option must be a number.');
        }

        $port = (int) $value;

        if (!$allocator->isAvailable($port, $reserved)) {
            throw new InvalidArgumentException(sprintf('Port %d is already taken; choose another one.', $port));
        }

        return $port;
    }
}

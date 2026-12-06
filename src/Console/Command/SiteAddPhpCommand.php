<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use InvalidArgumentException;
use OpenHosting\Site\PortAllocator;
use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Site\SiteStatus;
use OpenHosting\Support\DomainValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'site:add:php',
    description: 'Add a PHP site with its own Linux user, PHP-FPM pool and nginx vhost',
)]
final class SiteAddPhpCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site domain, for example example.com')
            ->addOption('site-user', null, InputOption::VALUE_REQUIRED, 'Linux user that owns the site (default: derived from the domain)')
            ->addOption('site-user-password', null, InputOption::VALUE_REQUIRED, 'Password for the site user (visible in "ps"; prefer --site-user-password-stdin)')
            ->addOption('site-user-password-stdin', null, InputOption::VALUE_NONE, 'Read the site-user password from stdin')
            ->addOption('ssh-key', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'SSH public key (or file with keys) for the site user; repeatable')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, sprintf('PHP version (default: %s)', DomainValidator::DEFAULT_PHP))
            ->addOption('root-directory', null, InputOption::VALUE_REQUIRED, sprintf('Public directory inside the site root (default: %s)', DomainValidator::DEFAULT_ROOT_DIRECTORY))
            ->addOption('php-fpm-port', null, InputOption::VALUE_REQUIRED, 'Loopback port of the site pool (default: the first free port in 9100-9199)')
            ->addOption('no-http3', null, InputOption::VALUE_NONE, 'Only write HTTP/2 listeners')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $domain = DomainValidator::assertDomain($this->requiredString($input, 'domain'));
            $siteUser = $this->siteUser($input, $domain);
            $phpVersion = DomainValidator::assertPhpVersion($this->stringOrDefault($input, 'php', DomainValidator::DEFAULT_PHP));
            $rootDirectory = DomainValidator::assertRootDirectory(
                $this->stringOrDefault($input, 'root-directory', DomainValidator::DEFAULT_ROOT_DIRECTORY),
            );
            $password = $this->password($input, $siteUser, $io);
            $sshKeys = $this->sshKeys($input);
            $http3 = $input->getOption('no-http3') !== true;

            $envFile = $input->getOption('env-file');
            $repository = SiteRepository::open(is_string($envFile) ? $envFile : null);
            $allocator = new PortAllocator();
            $port = $this->port($input, $allocator, $repository?->usedPorts() ?? []);

            $io->section(sprintf('Adding the PHP site %s', $domain));

            $status = SiteFactory::create()->apply(
                [
                    'domain' => $domain,
                    'siteUser' => $siteUser,
                    'phpVersion' => $phpVersion,
                    'phpFpmPort' => $port,
                    'rootDirectory' => $rootDirectory,
                    'http3' => $http3,
                    'password' => $password,
                    'sshKeys' => $sshKeys,
                ],
                static function (string $message) use ($io): void {
                    $io->writeln('  ' . $message);
                },
            );

            $this->persist($repository, $status, $rootDirectory, $status->http3, $io);
            $this->report($io, $status, $password !== null || $sshKeys !== []);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function persist(
        ?SiteRepository $repository,
        SiteStatus $status,
        string $rootDirectory,
        bool $http3,
        SymfonyStyle $io,
    ): void {
        if ($status->phpVersion === null || $status->phpFpmPort === null) {
            $io->warning('The site was provisioned but the PHP pool details are missing; the row was not stored.');

            return;
        }

        if ($repository === null) {
            $io->warning(sprintf(
                'The panel database is not reachable, so the site row for %s was not stored: the site works, but the panel UI does not list it yet. Fix database access and re-run.',
                $status->domain,
            ));

            return;
        }

        try {
            $repository->save(
                $status->domain,
                $status->siteUser,
                $status->phpVersion,
                $status->phpFpmPort,
                $rootDirectory,
                $http3,
            );
            $repository->recordEvent('site.add', sprintf('Site %s added for the user %s', $status->domain, $status->siteUser), [
                'domain' => $status->domain,
                'site_user' => $status->siteUser,
                'user_created' => $status->userCreated,
                'php_version' => $status->phpVersion,
                'php_fpm_port' => $status->phpFpmPort,
                'document_root' => $status->documentRoot,
            ]);
        } catch (Throwable $exception) {
            $io->warning(sprintf('The site is provisioned but could not be stored in the panel database: %s', $exception->getMessage()));
        }
    }

    private function report(SymfonyStyle $io, SiteStatus $status, bool $hasCredentials): void
    {
        $io->table(['Setting', 'Value'], [
            ['Site user', sprintf('%s (%s)', $status->siteUser, $status->userCreated ? 'created' : 'reused')],
            ['Document root', $status->documentRoot],
            ['PHP', sprintf('%s, pool on 127.0.0.1:%d', $status->phpVersion, $status->phpFpmPort)],
            ['Pool', $status->poolPath],
            ['Vhost', $status->vhostPath],
            ['Enabled via', $status->enabledDirectory],
            ['Loaded by nginx', $status->loaded ? 'yes' : sprintf('no - nginx.conf does not include %s/*.conf', $status->enabledDirectory)],
            ['URL', $status->url()],
        ]);

        if (!$status->isActive()) {
            $io->warning('The vhost is not part of the configuration nginx loaded; the site is not served yet.');

            return;
        }

        $io->success(sprintf('The site is served at %s', $status->url()));

        $notes = ['Only a self-signed placeholder certificate exists: browsers warn until a trusted certificate is issued for this domain.'];

        if (!$hasCredentials) {
            $notes[] = sprintf(
                'The site user "%s" is locked: add an SSH key (--ssh-key) or a password to upload files over SFTP/SSH.',
                $status->siteUser,
            );
        }

        $io->note($notes);
    }

    private function siteUser(InputInterface $input, string $domain): string
    {
        $value = $input->getOption('site-user');

        if (!is_string($value) || trim($value) === '') {
            return DomainValidator::siteUserFromDomain($domain);
        }

        return DomainValidator::assertSiteUser(trim($value));
    }

    private function password(InputInterface $input, string $siteUser, SymfonyStyle $io): ?string
    {
        $value = $input->getOption('site-user-password');
        $fromStdin = $input->getOption('site-user-password-stdin') === true;

        if ($fromStdin && is_string($value) && $value !== '') {
            throw new InvalidArgumentException('Use either --site-user-password or --site-user-password-stdin, not both.');
        }

        if ($fromStdin) {
            return DomainValidator::assertSiteUserPassword($this->readPasswordFromStdin(), $siteUser);
        }

        if (!is_string($value) || $value === '') {
            return null;
        }

        $io->warning('--site-user-password is visible to other local users through "ps"; prefer --site-user-password-stdin.');

        return DomainValidator::assertSiteUserPassword($value, $siteUser);
    }

    /**
     * @return list<string>
     */
    private function sshKeys(InputInterface $input): array
    {
        $value = $input->getOption('ssh-key');

        if (!is_array($value)) {
            return [];
        }

        $keys = [];

        foreach ($value as $key) {
            if (is_string($key) && trim($key) !== '') {
                $keys[] = trim($key);
            }
        }

        return $keys;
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

    private function requiredString(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    private function stringOrDefault(InputInterface $input, string $name, string $default): string
    {
        $value = $input->getOption($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function readPasswordFromStdin(): string
    {
        $contents = stream_get_contents(STDIN);

        if ($contents === false) {
            throw new InvalidArgumentException('Unable to read the site-user password from stdin.');
        }

        return rtrim($contents, "\r\n");
    }
}

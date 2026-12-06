<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use InvalidArgumentException;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Site\SiteStatus;
use OpenHosting\Site\SiteType;
use OpenHosting\Support\DomainValidator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Shared plumbing for every `site:add:*` command.
 *
 * PHP keeps its own command because it has the oldest, most tested option set;
 * the newer types share this class so the password-on-stdin rule, the SSH key
 * handling and the "the site works even when the row could not be written"
 * contract cannot drift between them.
 */
abstract class AbstractAddSiteCommand extends Command
{
    protected function addCommonOptions(): static
    {
        $this->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site domain, for example example.com')
            ->addOption('site-user', null, InputOption::VALUE_REQUIRED, 'Linux user that owns the site (default: derived from the domain)')
            ->addOption('site-user-password', null, InputOption::VALUE_REQUIRED, 'Password for the site user (visible in "ps"; prefer --site-user-password-stdin)')
            ->addOption('site-user-password-stdin', null, InputOption::VALUE_NONE, 'Read the site-user password from stdin')
            ->addOption('ssh-key', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'SSH public key (or file with keys) for the site user; repeatable')
            ->addOption('root-directory', null, InputOption::VALUE_REQUIRED, sprintf('Public directory inside the site root (default: %s)', DomainValidator::DEFAULT_ROOT_DIRECTORY))
            ->addOption('no-http3', null, InputOption::VALUE_NONE, 'Only write HTTP/2 listeners')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');

        return $this;
    }

    /**
     * @return array{
     *     domain: string,
     *     siteUser: string,
     *     rootDirectory: string,
     *     http3: bool,
     *     password: string|null,
     *     sshKeys: list<string>
     * }
     */
    protected function commonValues(InputInterface $input): array
    {
        $domain = DomainValidator::assertDomain($this->requiredString($input, 'domain'));
        $siteUser = $this->siteUser($input, $domain);
        $rootDirectory = DomainValidator::assertRootDirectory(
            $this->stringOrDefault($input, 'root-directory', DomainValidator::DEFAULT_ROOT_DIRECTORY),
        );

        return [
            'domain' => $domain,
            'siteUser' => $siteUser,
            'rootDirectory' => $rootDirectory,
            'http3' => $input->getOption('no-http3') !== true,
            'password' => $this->password($input, $siteUser),
            'sshKeys' => $this->sshKeys($input),
        ];
    }

    protected function repository(InputInterface $input): ?SiteRepository
    {
        $envFile = $input->getOption('env-file');

        return SiteRepository::open(is_string($envFile) ? $envFile : null);
    }

    protected function persist(SiteRepository $repository, SiteStatus $status): void
    {
        $repository->saveSite(
            $status->domain,
            $status->siteUser,
            $status->siteType,
            $status->phpVersion,
            $status->phpFpmPort,
            $status->documentRoot === '' ? DomainValidator::DEFAULT_ROOT_DIRECTORY : basename($status->documentRoot),
            $status->http3,
            $status->appPort,
            $status->appCommand,
            $status->reverseProxyUrl,
        );
        $repository->recordEvent('site.add', sprintf('Site %s (%s) added for the user %s', $status->domain, $status->siteType, $status->siteUser), [
            'domain' => $status->domain,
            'site_user' => $status->siteUser,
            'site_type' => $status->siteType,
            'php_version' => $status->phpVersion,
            'php_fpm_port' => $status->phpFpmPort,
            'app_port' => $status->appPort,
            'document_root' => $status->documentRoot,
        ]);
    }

    protected function report(SymfonyStyle $io, SiteStatus $status, bool $hasCredentials): void
    {
        $rows = [
            ['Site user', sprintf('%s (%s)', $status->siteUser, $status->userCreated ? 'created' : 'reused')],
            ['Type', SiteType::label($status->siteType)],
            ['Document root', $status->documentRoot],
        ];

        if ($status->isPhp()) {
            $rows[] = ['PHP', sprintf('%s, pool on 127.0.0.1:%s', $status->phpVersion ?? '(unset)', $status->phpFpmPort ?? '?')];
            $rows[] = ['Pool', $status->poolPath ?? '(not written)'];
        } elseif ($status->isApplication()) {
            $rows[] = ['Application', sprintf('%s on 127.0.0.1:%s', $status->appCommand ?? '(no command)', $status->appPort ?? '?')];
            $rows[] = ['Systemd unit', $status->systemdUnit ?? '(not written)'];
        } elseif ($status->siteType === SiteType::REVERSE_PROXY) {
            $rows[] = ['Upstream', $status->reverseProxyUrl ?? '(unset)'];
        }

        $rows[] = ['Vhost', $status->vhostPath ?? '(not written)'];
        $rows[] = ['Enabled via', $status->enabledDirectory];
        $rows[] = ['Loaded by nginx', $status->loaded ? 'yes' : sprintf('no - nginx.conf does not include %s/*.conf', $status->enabledDirectory)];
        $rows[] = ['URL', $status->url()];

        $io->table(['Setting', 'Value'], $rows);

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

    protected function requiredString(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    protected function stringOrDefault(InputInterface $input, string $name, string $default): string
    {
        $value = $input->getOption($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    protected function siteUser(InputInterface $input, string $domain): string
    {
        $value = $input->getOption('site-user');

        if (!is_string($value) || trim($value) === '') {
            return DomainValidator::siteUserFromDomain($domain);
        }

        return DomainValidator::assertSiteUser(trim($value));
    }

    protected function password(InputInterface $input, string $siteUser): ?string
    {
        $value = $input->getOption('site-user-password');
        $fromStdin = $input->getOption('site-user-password-stdin') === true;

        if ($fromStdin && is_string($value) && $value !== '') {
            throw new InvalidArgumentException('Use either --site-user-password or --site-user-password-stdin, not both.');
        }

        if ($fromStdin) {
            $contents = stream_get_contents(STDIN);

            if ($contents === false) {
                throw new InvalidArgumentException('Unable to read the site-user password from stdin.');
            }

            return DomainValidator::assertSiteUserPassword(rtrim($contents, "\r\n"), $siteUser);
        }

        if (!is_string($value) || $value === '') {
            return null;
        }

        return DomainValidator::assertSiteUserPassword($value, $siteUser);
    }

    /**
     * @return list<string>
     */
    protected function sshKeys(InputInterface $input): array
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

    protected function fail(SymfonyStyle $io, Throwable $exception): int
    {
        $io->error($exception->getMessage());

        return Command::FAILURE;
    }

    protected function ensureRepository(InputInterface $input, SymfonyStyle $io): ?SiteRepository
    {
        $repository = $this->repository($input);

        if ($repository === null) {
            $io->warning('The panel database is not reachable; the site will work but the panel will not list it. Fix the database and re-run.');
        }

        return $repository;
    }
}

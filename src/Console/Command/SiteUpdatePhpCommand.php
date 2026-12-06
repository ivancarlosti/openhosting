<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteFactory;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'site:update:php',
    description: 'Change the PHP version, document root or HTTP/3 setting of an existing PHP site',
)]
final class SiteUpdatePhpCommand extends AbstractSiteCommand
{
    protected function configure(): void
    {
        $this
            ->addSiteOptions()
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'New PHP version (default: keep the current one)')
            ->addOption('root-directory', null, InputOption::VALUE_REQUIRED, 'New public directory inside the site root (default: keep the current one)')
            ->addOption('http3', null, InputOption::VALUE_NEGATABLE, 'Enable or disable the HTTP/3 listeners (default: keep the current setting)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);

            if ($site->phpFpmPort === null) {
                throw new RuntimeException(sprintf(
                    'The stored row of %s has no PHP-FPM port, so its pool cannot be rewritten; '
                    . 'run "ohctl db:migrate --force" and re-add the site with "ohctl site:add:php".',
                    $site->domain,
                ));
            }

            $phpVersion = DomainValidator::assertPhpVersion($this->stringOption($input, 'php') ?? $site->phpVersion);
            $rootDirectory = DomainValidator::assertRootDirectory(
                $this->stringOption($input, 'root-directory') ?? $site->rootDirectory,
            );
            $http3Option = $input->getOption('http3');
            $http3 = is_bool($http3Option) ? $http3Option : $site->http3;

            if ($phpVersion === $site->phpVersion && $rootDirectory === $site->rootDirectory && $http3 === $site->http3) {
                $io->note(sprintf(
                    '%s already runs PHP %s from %s with HTTP/3 %s; nothing to change.',
                    $site->domain,
                    $site->phpVersion,
                    $site->rootDirectory,
                    $site->http3 ? 'enabled' : 'disabled',
                ));

                return Command::SUCCESS;
            }

            $io->section(sprintf('Updating %s', $site->domain));

            $status = SiteFactory::create()->change([
                'domain' => $site->domain,
                'siteUser' => $site->siteUser,
                'phpVersion' => $phpVersion,
                'phpFpmPort' => $site->phpFpmPort,
                'rootDirectory' => $rootDirectory,
                'http3' => $http3,
                'previousPhpVersion' => $site->phpVersion,
            ], $this->logger($io));

            $repository->save(
                $status->domain,
                $status->siteUser,
                $status->phpVersion,
                $status->phpFpmPort,
                $rootDirectory,
                $http3,
            );

            $repository->recordEvent(
                'site.update',
                sprintf('Site %s updated to PHP %s', $status->domain, $status->phpVersion),
                [
                    'domain' => $status->domain,
                    'site_user' => $status->siteUser,
                    'php_version' => $status->phpVersion,
                    'previous_php_version' => $site->phpVersion,
                    'root_directory' => $rootDirectory,
                    'http3' => $http3,
                ],
            );

            $io->table(['Setting', 'Value'], $this->row($repository->find($status->domain) ?? $site));

            if (!$status->loaded) {
                $io->warning(sprintf(
                    'The vhost is not part of the configuration nginx loaded; check that nginx.conf includes %s/*.conf.',
                    $status->enabledDirectory,
                ));

                return Command::SUCCESS;
            }

            $io->success(sprintf('%s is served from %s with PHP %s.', $status->domain, $status->documentRoot, $status->phpVersion));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

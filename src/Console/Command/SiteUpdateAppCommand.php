<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\PortAllocator;
use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Site\SiteStatus;
use OpenHosting\Site\SiteSummary;
use OpenHosting\Site\SiteType;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:update:app', description: 'Change a static, Node.js, Python or reverse-proxy site')]
final class SiteUpdateAppCommand extends AbstractSiteCommand
{
    protected function configure(): void
    {
        $this
            ->addSiteOptions()
            ->addOption('app-port', null, InputOption::VALUE_REQUIRED, 'New loopback port for Node.js/Python')
            ->addOption('app-command', null, InputOption::VALUE_REQUIRED, 'New systemd ExecStart command')
            ->addOption('proxy-url', null, InputOption::VALUE_REQUIRED, 'New upstream URL for a reverse proxy')
            ->addOption('root-directory', null, InputOption::VALUE_REQUIRED, 'New public directory inside the site root')
            ->addOption('http3', null, InputOption::VALUE_NEGATABLE, 'Enable or disable HTTP/3 (default: keep the current setting)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);

            if ($site->isPhp()) {
                throw new RuntimeException(sprintf('%s is a PHP site; use "site:update:php".', $site->domain));
            }

            $changes = [];
            $rootDirectory = $this->stringOption($input, 'root-directory');

            if ($rootDirectory !== null) {
                $changes['rootDirectory'] = DomainValidator::assertRootDirectory($rootDirectory);
            }

            $http3Option = $input->getOption('http3');

            if (is_bool($http3Option)) {
                $changes['http3'] = $http3Option;
            }

            if (SiteType::isApplication($site->siteType)) {
                $appPort = $this->stringOption($input, 'app-port');

                if ($appPort !== null) {
                    if (!ctype_digit($appPort)) {
                        throw new RuntimeException('--app-port must be a number.');
                    }

                    $reserved = array_values(array_filter(
                        $repository->usedAppPorts(),
                        static fn (int $used): bool => $used !== $site->appPort,
                    ));
                    $port = (int) $appPort;

                    if (!(new PortAllocator(first: 3000, last: 3999))->isAvailable($port, $reserved)) {
                        throw new RuntimeException(sprintf('Port %d is already taken.', $port));
                    }

                    $changes['appPort'] = $port;
                }

                $appCommand = $this->stringOption($input, 'app-command');

                if ($appCommand !== null) {
                    $changes['appCommand'] = $appCommand;
                }
            }

            if ($site->siteType === SiteType::REVERSE_PROXY) {
                $proxyUrl = $this->stringOption($input, 'proxy-url');

                if ($proxyUrl !== null) {
                    $changes['reverseProxyUrl'] = $proxyUrl;
                }
            }

            if ($changes === []) {
                $io->note(sprintf('%s has no non-PHP setting to change; nothing was updated.', $site->domain));

                return Command::SUCCESS;
            }

            $io->section(sprintf('Updating %s', $site->domain));
            $status = SiteFactory::create()->update($site, $changes, $this->logger($io));
            $this->persist($repository, $status, $site);
            $repository->recordEvent('site.update', sprintf('Site %s updated (%s)', $status->domain, $status->siteType), [
                'domain' => $status->domain,
                'site_type' => $status->siteType,
                'app_port' => $status->appPort,
                'app_command' => $status->appCommand,
                'reverse_proxy_url' => $status->reverseProxyUrl,
                'root_directory' => $status->documentRoot === '' ? null : basename($status->documentRoot),
                'http3' => $status->http3,
            ]);

            $io->table(['Setting', 'Value'], $this->rows($repository->find($status->domain) ?? $site));

            if (!$status->loaded) {
                $io->warning(sprintf('The vhost is not part of the configuration nginx loaded; check %s/*.conf.', $status->enabledDirectory));

                return Command::SUCCESS;
            }

            $io->success(sprintf('%s updated.', $status->domain));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function persist(SiteRepository $repository, SiteStatus $status, SiteSummary $previous): void
    {
        $repository->saveSite(
            $status->domain,
            $status->siteUser,
            $status->siteType,
            $status->phpVersion,
            $status->phpFpmPort,
            $status->documentRoot === '' ? $previous->rootDirectory : basename($status->documentRoot),
            $status->http3,
            $status->appPort,
            $status->appCommand,
            $status->reverseProxyUrl,
        );
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteProvisioner;
use OpenHosting\Site\SiteType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:add:reverse-proxy', description: 'Add a site that proxies requests to another HTTP server')]
final class SiteAddReverseProxyCommand extends AbstractAddSiteCommand
{
    protected function configure(): void
    {
        $this->addCommonOptions()
            ->addOption('proxy-url', null, InputOption::VALUE_REQUIRED, 'Upstream URL, for example http://127.0.0.1:3000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $values = $this->commonValues($input);
            $proxyUrl = SiteProvisioner::assertProxyUrl($this->requiredString($input, 'proxy-url'));
            $repository = $this->ensureRepository($input, $io);

            $io->section(sprintf('Adding the reverse-proxy site %s', $values['domain']));

            $status = SiteFactory::create()->apply($values + [
                'siteType' => SiteType::REVERSE_PROXY,
                'reverseProxyUrl' => $proxyUrl,
            ], static function (string $message) use ($io): void {
                $io->writeln('  ' . $message);
            });

            if ($repository !== null) {
                $this->persist($repository, $status);
            }

            $this->report($io, $status, $values['password'] !== null || $values['sshKeys'] !== []);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return $this->fail($io, $exception);
        }
    }
}

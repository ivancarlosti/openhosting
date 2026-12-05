<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Panel\PanelConfig;
use OpenHosting\Panel\PanelDomainFactory;
use OpenHosting\Support\DomainValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'panel:domain:remove', description: 'Remove the dashboard domain and fall back to the :8443 listener')]
final class PanelDomainRemoveCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Hostname to remove (defaults to the stored one)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Confirm the removal')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $envFile = $input->getOption('env-file');
            $config = PanelConfig::open(is_string($envFile) ? $envFile : null);
            $option = $input->getOption('domain');

            $domain = is_string($option) && trim($option) !== ''
                ? DomainValidator::assertDomain($option)
                : $config?->domain();

            if ($domain === null) {
                $io->warning('No dashboard domain is configured; nothing to remove.');

                return Command::SUCCESS;
            }

            if ($input->getOption('force') !== true) {
                $io->error(sprintf(
                    'This removes the dashboard vhost for %s. Re-run with --force to confirm; the certificate files are kept.',
                    $domain,
                ));

                return Command::FAILURE;
            }

            $panel = PanelDomainFactory::create();
            $panel->remove($domain);

            if ($config !== null) {
                try {
                    $config->clearDomain();
                    $config->recordEvent('panel.domain', sprintf('Dashboard domain %s removed', $domain), ['domain' => $domain]);
                } catch (Throwable $exception) {
                    $io->warning(sprintf('The vhost was removed, but the setting could not be cleared: %s', $exception->getMessage()));
                }
            }

            $io->success(sprintf(
                'Dashboard domain %s removed; the panel is reachable on its :8443 listener again. Certificate files in /etc/openhosting/ssl/sites were kept.',
                $domain,
            ));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

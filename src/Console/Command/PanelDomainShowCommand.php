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

#[AsCommand(name: 'panel:domain:show', description: 'Show the dashboard domain, its vhost and its certificate')]
final class PanelDomainShowCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Inspect this hostname instead of the stored one')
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
                $io->warning('No dashboard domain is configured; the panel is only reachable on its :8443 listener.');
                $io->text('Set one with: sudo ohctl panel:domain:set --domain=cp.example.com --email=you@example.com');

                return Command::SUCCESS;
            }

            $status = PanelDomainFactory::create()->status($domain);

            $io->table(['Setting', 'Value'], [
                ['Stored domain', $config === null ? 'unknown (database not reachable)' : ($config->domain() ?? 'not configured')],
                ['ACME e-mail', $config?->get('acme.email') ?? '-'],
                ['Dashboard URL', $status->url()],
                ['Vhost file', $status->vhostPresent ? $status->vhostPath : 'missing'],
                ['Enabled via', $status->enabledDirectory],
                ['Enabled', $status->vhostEnabled ? 'yes' : 'no'],
                ['Loaded by nginx', $status->loaded ? 'yes' : 'no'],
                ['Certificate', $status->certificateType ?? 'missing'],
                ['Issuer', $status->issuer ?? '-'],
                ['Expires', $status->notAfter ?? '-'],
            ]);

            if (!$status->isActive()) {
                $io->warning('The vhost is not active; the dashboard keeps working on its :8443 listener.');
            }

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

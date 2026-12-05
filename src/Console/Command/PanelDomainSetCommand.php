<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Panel\PanelConfig;
use OpenHosting\Panel\PanelDomainFactory;
use OpenHosting\Panel\PanelDomainStatus;
use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\EmailValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'panel:domain:set',
    description: 'Serve the dashboard on a custom domain and issue its Let\'s Encrypt certificate',
)]
final class PanelDomainSetCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Dashboard hostname, for example cp.example.com')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'ACME account e-mail (recommended: expiry warnings)')
            ->addOption('no-acme', null, InputOption::VALUE_NONE, 'Only write the vhost and a self-signed certificate')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $domain = DomainValidator::assertDomain($this->requiredString($input, 'domain'));
            $email = $this->optionalEmail($input);
            $envFile = $input->getOption('env-file');
            $config = PanelConfig::open(is_string($envFile) ? $envFile : null);
            $previous = $config?->domain();

            $panel = PanelDomainFactory::create();

            $io->section(sprintf('Serving the dashboard at https://%s', $domain));

            $status = $panel->apply(
                $domain,
                $email,
                $input->getOption('no-acme') !== true,
                static function (string $message) use ($io): void {
                    $io->writeln('  ' . $message);
                },
            );

            if ($previous !== null && $previous !== $domain) {
                try {
                    $panel->remove($previous);
                    $io->writeln(sprintf('  Removed the previous dashboard vhost for %s.', $previous));
                } catch (Throwable $exception) {
                    $io->warning(sprintf('The previous vhost for %s could not be removed: %s', $previous, $exception->getMessage()));
                }
            }

            $this->persist($config, $domain, $email, $status, $io);
            $this->report($io, $status);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function persist(
        ?PanelConfig $config,
        string $domain,
        ?string $email,
        PanelDomainStatus $status,
        SymfonyStyle $io,
    ): void {
        if ($config === null) {
            $io->warning(
                'The panel database is not reachable, so panel.domain was not stored: the nginx vhost is in place but the panel UI does not know the domain yet. Fix database access and re-run.',
            );

            return;
        }

        try {
            $config->setDomain($domain, $email, $status);
            $config->recordEvent('panel.domain', sprintf('Dashboard domain set to %s', $domain), [
                'domain' => $domain,
                'certificate' => $status->certificateType,
                'issuer' => $status->issuer,
                'not_after' => $status->notAfter,
                'url' => $status->url(),
            ]);
        } catch (Throwable $exception) {
            $io->warning(sprintf('Unable to store panel.domain: %s', $exception->getMessage()));
        }
    }

    private function report(SymfonyStyle $io, PanelDomainStatus $status): void
    {
        $io->table(['Setting', 'Value'], [
            ['Dashboard URL', $status->url()],
            ['Vhost', $status->vhostPath],
            ['Enabled via', $status->enabledDirectory],
            ['Loaded by nginx', $status->loaded ? 'yes' : sprintf('no - nginx.conf does not include %s/*.conf', $status->enabledDirectory)],
            ['Certificate', $status->certificateType ?? 'missing'],
            ['Issuer', $status->issuer ?? '-'],
            ['Expires', $status->notAfter ?? '-'],
            ['HTTP/3', $status->certificateType === 'letsencrypt' ? 'advertised (Alt-Svc)' : 'listens, not advertised until a trusted certificate exists'],
        ]);

        if (!$status->isActive()) {
            $io->warning('The vhost is not part of the configuration nginx loaded; the dashboard keeps working on its :8443 listener.');

            return;
        }

        $io->success(sprintf('The dashboard is served at %s', $status->url()));

        if ($status->certificateType !== 'letsencrypt') {
            $io->note([
                'No trusted certificate yet: the dashboard uses the self-signed placeholder.',
                'Point an A/AAAA record at this server, keep port 80 reachable and re-run to obtain a Let\'s Encrypt certificate.',
            ]);
        }
    }

    private function requiredString(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    private function optionalEmail(InputInterface $input): ?string
    {
        $value = $input->getOption('email');

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return EmailValidator::assert($value);
    }
}

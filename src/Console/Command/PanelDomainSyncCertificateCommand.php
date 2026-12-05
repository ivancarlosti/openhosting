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

/**
 * certbot deploy hook (`--deploy-hook "ohctl panel:domain:sync-certificate
 * --domain=cp.example.com"`): install the renewed lineage and reload nginx, so a
 * renewal never leaves the old certificate in use.
 */
#[AsCommand(
    name: 'panel:domain:sync-certificate',
    description: 'Install the renewed certificate for the dashboard domain and reload nginx',
)]
final class PanelDomainSyncCertificateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Dashboard hostname the certificate belongs to')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $value = $input->getOption('domain');

            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException('The --domain option is required.');
            }

            $domain = DomainValidator::assertDomain($value);
            $envFile = $input->getOption('env-file');

            $status = PanelDomainFactory::create()->syncCertificate(
                $domain,
                static function (string $message) use ($io): void {
                    $io->writeln('  ' . $message);
                },
            );

            $config = PanelConfig::open(is_string($envFile) ? $envFile : null);

            if ($config !== null && $config->domain() === $domain) {
                try {
                    $config->setDomain($domain, null, $status);
                    $config->recordEvent('panel.certificate', sprintf('Dashboard certificate renewed for %s', $domain), [
                        'domain' => $domain,
                        'issuer' => $status->issuer,
                        'not_after' => $status->notAfter,
                    ]);
                } catch (Throwable $exception) {
                    $io->warning(sprintf('Unable to update the certificate metadata: %s', $exception->getMessage()));
                }
            }

            $io->success(sprintf(
                'Certificate for %s synchronized (issuer %s, expires %s).',
                $domain,
                $status->issuer ?? 'unknown',
                $status->notAfter ?? 'unknown',
            ));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

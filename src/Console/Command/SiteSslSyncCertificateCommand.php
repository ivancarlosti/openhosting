<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Certificate\AcmeClient;
use OpenHosting\Certificate\CertificateStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:ssl:sync-certificate', description: "Install a renewed Let's Encrypt certificate and reload the site vhost")]
final class SiteSslSyncCertificateCommand extends AbstractSiteCertificateCommand
{
    protected function configure(): void
    {
        $this->addCertificateOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);
            $certificates = new CertificateStore();
            $acme = new AcmeClient(certificates: $certificates);

            $io->section(sprintf('Installing the renewed certificate for %s', $site->domain));
            $this->installCertificate($certificates, $acme, $site->domain, $io);
            $this->refresh($site, $io);
            $repository->recordEvent('site.ssl.sync', sprintf('Renewed certificate installed for %s', $site->domain), [
                'domain' => $site->domain,
            ]);

            $io->success(sprintf('The renewed certificate for %s is installed and nginx was reloaded.', $site->domain));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return $this->failure($io, $exception);
        }
    }
}

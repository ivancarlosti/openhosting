<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Certificate\AcmeClient;
use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Support\EmailValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:ssl:install', description: "Request a Let's Encrypt certificate for a site and enable HTTP/3") ]
final class SiteSslInstallCommand extends AbstractSiteCertificateCommand
{
    protected function configure(): void
    {
        $this->addCertificateOptions()
            ->addOption('email', null, InputOption::VALUE_REQUIRED, "Let's Encrypt account e-mail")
            ->addOption('no-acme', null, InputOption::VALUE_NONE, 'Only refresh the vhost/self-signed placeholder');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);
            $certificates = new CertificateStore();
            $certificates->ensureDirectories();
            $acme = new AcmeClient(certificates: $certificates);

            if ($input->getOption('no-acme') === true) {
                if (!$certificates->has($site->domain)) {
                    $certificates->createSelfSigned($site->domain);
                }

                $this->refresh($site, $io);
                $io->success(sprintf('Refreshed %s with its current certificate (no ACME request).', $site->domain));

                return Command::SUCCESS;
            }

            if (!$acme->isInstalled()) {
                $io->writeln('  certbot is not installed; installing it with apt-get.');
                $install = $acme->installPackage();

                if (!$install->successful()) {
                    throw new \RuntimeException(sprintf('Unable to install certbot (%s).', $install->describe()));
                }
            }

            $email = $input->getOption('email');
            $email = is_string($email) && trim($email) !== '' ? EmailValidator::assert(trim($email)) : null;
            $hook = sprintf('/usr/local/bin/ohctl site:ssl:sync-certificate --domain=%s', $site->domain);

            $io->section(sprintf('Requesting a certificate for %s', $site->domain));
            $result = $acme->issue($site->domain, $email, $hook);

            if (!$result->successful()) {
                throw new \RuntimeException(sprintf(
                    "Let's Encrypt did not issue a certificate for %s (%s). Point DNS at this server, keep port 80 open, then retry.",
                    $site->domain,
                    $result->describe(),
                ));
            }

            $this->installCertificate($certificates, $acme, $site->domain, $io);
            $this->refresh($site, $io);
            $repository->recordEvent('site.ssl.install', sprintf("Let's Encrypt certificate installed for %s", $site->domain), [
                'domain' => $site->domain,
            ]);

            $io->success(sprintf('%s now uses a trusted certificate; HTTP/3 is advertised in its vhost.', $site->domain));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return $this->failure($io, $exception);
        }
    }
}

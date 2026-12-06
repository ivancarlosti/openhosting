<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Nginx\Nginx;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:ssl:show', description: 'Show the certificate and vhost state of a site')]
final class SiteSslShowCommand extends AbstractSiteCertificateCommand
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
            $details = $certificates->inspect($site->domain);
            $nginx = new Nginx();
            $vhostPath = sprintf('/etc/nginx/sites-available/%s.conf', $site->domain);

            $io->table(['Setting', 'Value'], [
                ['Domain', $site->domain],
                ['Certificate', $certificates->has($site->domain) ? $certificates->certificatePath($site->domain) : '(none)'],
                ['Type', $details === null ? '(none)' : ($details['trusted'] ? "Let's Encrypt / CA" : 'self-signed placeholder')],
                ['Issuer', $details['issuer'] ?? '(none)'],
                ['Expires', $details['not_after'] ?? '(unknown)'],
                ['Vhost', is_file($vhostPath) ? $vhostPath : '(missing)'],
                ['Loaded by nginx', $nginx->isServerNameLoaded($site->domain) ? 'yes' : 'no'],
                ['HTTP/3 stored', $site->http3 ? 'enabled' : 'disabled'],
            ]);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return $this->failure($io, $exception);
        }
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Certificate\AcmeClient;
use OpenHosting\Certificate\CertificateStore;
use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Site\SiteSummary;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Shared plumbing for the per-site certificate commands.
 */
abstract class AbstractSiteCertificateCommand extends Command
{
    protected function addCertificateOptions(): static
    {
        $this->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site domain')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');

        return $this;
    }

    protected function repository(InputInterface $input): SiteRepository
    {
        $envFile = $input->getOption('env-file');
        $repository = SiteRepository::open(is_string($envFile) ? $envFile : null);

        if ($repository === null) {
            throw new RuntimeException('The panel database is not reachable; fix /opt/openhosting/shared/.env and run "ohctl db:check".');
        }

        return $repository;
    }

    protected function site(InputInterface $input, SiteRepository $repository): SiteSummary
    {
        $domain = DomainValidator::assertDomain($this->required($input, 'domain'));
        $site = $repository->find($domain);

        if ($site === null) {
            throw new RuntimeException(sprintf('No site "%s" is stored in the panel database.', $domain));
        }

        return $site;
    }

    protected function required(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    /**
     * @return callable(string): void
     */
    protected function logger(SymfonyStyle $io): callable
    {
        return static function (string $message) use ($io): void {
            $io->writeln('  ' . $message);
        };
    }

    protected function installCertificate(CertificateStore $certificates, AcmeClient $acme, string $domain, SymfonyStyle $io): void
    {
        $material = $acme->readCertificate($domain);
        $certificates->install($domain, $material['certificate'], $material['key']);
        $io->writeln(sprintf('  Certificate installed: %s', $certificates->certificatePath($domain)));
    }

    protected function refresh(SiteSummary $site, SymfonyStyle $io): bool
    {
        return SiteFactory::create()->refresh($site, $this->logger($io));
    }

    /**
     * @return int command exit code
     */
    protected function failure(SymfonyStyle $io, Throwable $exception): int
    {
        $io->error($exception->getMessage());

        return Command::FAILURE;
    }
}

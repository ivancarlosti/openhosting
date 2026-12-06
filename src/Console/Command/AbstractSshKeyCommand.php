<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\LinuxUser;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

abstract class AbstractSshKeyCommand extends Command
{
    protected function addSshKeyOptions(): static
    {
        $this->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site domain')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');

        return $this;
    }

    /**
     * @return array{domain: string, site_user: string}
     */
    protected function site(InputInterface $input): array
    {
        $value = $input->getOption('domain');

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('The --domain option is required.');
        }

        $domain = DomainValidator::assertDomain(trim($value));
        $envFile = $input->getOption('env-file');
        $repository = SiteRepository::open(is_string($envFile) ? $envFile : null);

        if ($repository === null) {
            throw new RuntimeException('The panel database is not reachable; run "ohctl db:check".');
        }

        $site = $repository->find($domain);

        if ($site === null) {
            throw new RuntimeException(sprintf('No site "%s" exists.', $domain));
        }

        return ['domain' => $domain, 'site_user' => $site->siteUser];
    }

    protected function users(): LinuxUser
    {
        return new LinuxUser();
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Auth\UserRepository;
use OpenHosting\Database\Connection;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\Env;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

abstract class AbstractUserSiteCommand extends Command
{
    protected function addUserSiteOptions(): static
    {
        $this
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Panel username')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site domain')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');

        return $this;
    }

    /**
     * @return array{user: \OpenHosting\Auth\User, sites: SiteRepository}
     */
    protected function context(InputInterface $input): array
    {
        $username = $input->getOption('username');

        if (!is_string($username) || trim($username) === '') {
            throw new \InvalidArgumentException('The --username option is required.');
        }

        $envFile = $input->getOption('env-file');

        try {
            $env = Env::locate(is_string($envFile) ? $envFile : null);
            $pdo = Connection::panel($env);
        } catch (\Throwable $exception) {
            throw new RuntimeException('The panel database is not reachable: ' . $exception->getMessage());
        }

        $user = (new UserRepository($pdo))->findByLogin(trim($username));

        if ($user === null || $user->username !== trim($username)) {
            throw new RuntimeException(sprintf('No panel account named "%s" exists.', $username));
        }

        return ['user' => $user, 'sites' => new SiteRepository($pdo)];
    }

    protected function domain(InputInterface $input): string
    {
        $domain = $input->getOption('domain');

        if (!is_string($domain) || trim($domain) === '') {
            throw new \InvalidArgumentException('The --domain option is required.');
        }

        return DomainValidator::assertDomain(trim($domain));
    }
}

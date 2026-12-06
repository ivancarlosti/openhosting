<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Auth\UserRepository;
use OpenHosting\Database\Connection;
use OpenHosting\Support\Env;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

abstract class AbstractUserCommand extends Command
{
    protected function addUserOptions(): static
    {
        $this->addOption('username', null, InputOption::VALUE_REQUIRED, 'Panel username')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');

        return $this;
    }

    protected function repository(InputInterface $input): UserRepository
    {
        $envFile = $input->getOption('env-file');

        try {
            $env = Env::locate(is_string($envFile) ? $envFile : null);

            return new UserRepository(Connection::fromEnv($env));
        } catch (\Throwable $exception) {
            throw new RuntimeException('The panel database is not reachable: ' . $exception->getMessage());
        }
    }

    protected function username(InputInterface $input): string
    {
        $value = $input->getOption('username');

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('The --username option is required.');
        }

        return trim($value);
    }
}

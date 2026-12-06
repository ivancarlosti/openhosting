<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Auth\UserRepository;
use OpenHosting\Database\Connection;
use OpenHosting\Support\Env;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Recovery path for a lost authenticator: root can clear a TOTP secret without
 * the account password. Every use is visible in the `events` table when the
 * command records it.
 */
#[AsCommand(name: 'user:2fa:disable', description: 'Remove TOTP from a panel account (recovery)')]
final class UserTotpDisableCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Panel username')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $username = $input->getOption('username');

            if (!is_string($username) || trim($username) === '') {
                throw new \RuntimeException('The --username option is required.');
            }

            $envFile = $input->getOption('env-file');
            $env = Env::locate(is_string($envFile) ? $envFile : null);
            $pdo = Connection::panel($env);
            $repository = new UserRepository($pdo);
            $user = $repository->findByLogin(trim($username));

            if ($user === null || $user->username !== trim($username)) {
                throw new \RuntimeException(sprintf('No panel account named "%s" exists.', $username));
            }

            if ($input->getOption('force') !== true && !$io->confirm(sprintf('Disable TOTP for %s?', $user->username), false)) {
                $io->writeln('Nothing was changed.');

                return Command::SUCCESS;
            }

            $repository->setTotp($user->id, null, false);
            $io->success(sprintf('TOTP is disabled for "%s"; sign in with the password only.', $user->username));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

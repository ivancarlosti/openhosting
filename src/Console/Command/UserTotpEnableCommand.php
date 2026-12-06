<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Auth\AuthService;
use OpenHosting\Auth\Totp;
use OpenHosting\Auth\UserRepository;
use OpenHosting\Database\Connection;
use OpenHosting\Database\CredentialCipher;
use OpenHosting\Support\Env;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'user:2fa:enable', description: 'Enrol TOTP for a panel account')]
final class UserTotpEnableCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Panel username')
            ->addOption('code', null, InputOption::VALUE_REQUIRED, 'Current authenticator code')
            ->addOption('secret', null, InputOption::VALUE_REQUIRED, 'Existing base32 secret (default: generate one)')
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
            $auth = new AuthService(
                new UserRepository($pdo),
                cipher: CredentialCipher::fromEnv($env),
            );
            $user = (new UserRepository($pdo))->findByLogin(trim($username));

            if ($user === null || $user->username !== trim($username)) {
                throw new \RuntimeException(sprintf('No panel account named "%s" exists.', $username));
            }

            $secret = $input->getOption('secret');
            $secret = is_string($secret) && trim($secret) !== '' ? strtoupper(trim($secret)) : Totp::generateSecret();
            $code = $input->getOption('code');
            $code = is_string($code) && trim($code) !== '' ? trim($code) : (string) $io->ask('Current 6-digit code');

            $io->table(['Setting', 'Value'], [
                ['Account', $user->username],
                ['Secret', $secret],
                ['URI', Totp::uri($secret, $user->username)],
            ]);

            if (!$auth->enableTotp($user->id, $secret, $code)) {
                throw new \RuntimeException('The code is not valid; the TOTP secret was not enabled.');
            }

            $io->success(sprintf('TOTP is enabled for "%s".', $user->username));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

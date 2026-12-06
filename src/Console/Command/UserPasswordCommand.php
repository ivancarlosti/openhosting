<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Auth\PasswordHasher;
use OpenHosting\Auth\PasswordPolicy;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'user:password', description: 'Change a panel account password (reads it from stdin)')]
final class UserPasswordCommand extends AbstractUserCommand
{
    protected function configure(): void
    {
        $this->addUserOptions()
            ->addOption('password-stdin', null, InputOption::VALUE_NONE, 'Read the password from stdin (default)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $username = $this->username($input);
            $user = $repository->findByLogin($username);

            if ($user === null || $user->username !== $username) {
                throw new \RuntimeException(sprintf('No panel account named "%s" exists.', $username));
            }

            $contents = stream_get_contents(STDIN);

            if ($contents === false || trim($contents) === '') {
                throw new \RuntimeException('The new password must be provided on stdin.');
            }

            $password = rtrim($contents, "\r\n");
            PasswordPolicy::assert($password, $user->username, $user->email);
            $repository->updatePasswordHash($user->id, (new PasswordHasher())->hash($password));
            // Clear the lockout counter without pretending the operator signed
            // in: last_login_at is only written by an actual login.
            $repository->recordFailure($user->id, 0, null);

            $io->success(sprintf('Password changed for "%s"; the lockout counter was cleared.', $username));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

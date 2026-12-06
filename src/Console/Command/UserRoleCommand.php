<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Auth\AccountValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'user:role', description: 'Change the role of a panel account')]
final class UserRoleCommand extends AbstractUserCommand
{
    protected function configure(): void
    {
        $this->addUserOptions()
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'admin, site-manager or user');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $username = $this->username($input);
            $role = $input->getOption('role');

            if (!is_string($role) || trim($role) === '') {
                throw new \RuntimeException('The --role option is required.');
            }

            $role = AccountValidator::assertRole($role);
            $user = $repository->findByLogin($username);

            if ($user === null || $user->username !== $username) {
                throw new \RuntimeException(sprintf('No panel account named "%s" exists.', $username));
            }

            if ($user->role === 'admin' && $role !== 'admin' && $repository->countAdmins() <= 1) {
                throw new \RuntimeException('Refusing to demote the last active administrator; promote another account first.');
            }

            $repository->setRole($user->id, $role);
            $io->success(sprintf('"%s" now has the role "%s".', $username, $role));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

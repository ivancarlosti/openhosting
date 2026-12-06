<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'user:list', description: 'List panel accounts')]
final class UserListCommand extends AbstractUserCommand
{
    protected function configure(): void
    {
        $this->addOption('env-file', null, \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $rows = [];

            foreach ($this->repository($input)->all() as $user) {
                $rows[] = [
                    (string) $user->id,
                    $user->username,
                    $user->email,
                    $user->role,
                    $user->status,
                    $user->lastLoginAt?->format('Y-m-d H:i') ?? 'never',
                ];
            }

            $io->table(['ID', 'Username', 'E-mail', 'Role', 'Status', 'Last sign-in'], $rows);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

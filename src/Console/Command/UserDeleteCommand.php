<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'user:delete', description: 'Delete a panel account')]
final class UserDeleteCommand extends AbstractUserCommand
{
    protected function configure(): void
    {
        $this->addUserOptions()
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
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

            if ($user->role === 'admin' && $repository->countAdmins() <= 1) {
                throw new \RuntimeException('Refusing to delete the last active administrator; create another admin first.');
            }

            if ($input->getOption('force') !== true && !$io->confirm(sprintf('Delete the panel account %s?', $username), false)) {
                $io->writeln('Nothing was deleted.');

                return Command::SUCCESS;
            }

            $repository->delete($user->id);
            $io->success(sprintf('Panel account "%s" deleted.', $username));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\LinuxUser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'sshkey:list', description: 'List the SSH public keys of a site user')]
final class SshKeyListCommand extends AbstractSshKeyCommand
{
    protected function configure(): void
    {
        $this->addSshKeyOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $site = $this->site($input);
            $keys = $this->users()->authorizedKeys($site['site_user']);

            if ($keys === []) {
                $io->note(sprintf('%s has no installed SSH keys.', $site['site_user']));

                return Command::SUCCESS;
            }

            $rows = [];

            foreach ($keys as $line) {
                $rows[] = [LinuxUser::fingerprint($line), $line];
            }

            $io->table(['Fingerprint', 'Key'], $rows);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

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

#[AsCommand(name: 'sshkey:remove', description: 'Remove an SSH public key from a site user')]
final class SshKeyRemoveCommand extends AbstractSshKeyCommand
{
    protected function configure(): void
    {
        $this->addSshKeyOptions()
            ->addOption('fingerprint', null, InputOption::VALUE_REQUIRED, 'SHA256 fingerprint printed by sshkey:list')
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'Exact public key line to remove');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $site = $this->site($input);
            $fingerprint = $input->getOption('fingerprint');
            $key = $input->getOption('key');
            $needle = is_string($fingerprint) && trim($fingerprint) !== ''
                ? trim($fingerprint)
                : (is_string($key) ? trim($key) : '');

            if ($needle === '') {
                throw new \RuntimeException('Pass --fingerprint or --key.');
            }

            $removed = $this->users()->removeSshKey($site['site_user'], $needle);

            if ($removed === 0) {
                $io->warning('No matching key was found.');

                return Command::SUCCESS;
            }

            $io->success(sprintf('Removed %d key(s) from %s.', $removed, $site['site_user']));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

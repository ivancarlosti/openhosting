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

#[AsCommand(name: 'sshkey:add', description: 'Install an SSH public key for a site user')]
final class SshKeyAddCommand extends AbstractSshKeyCommand
{
    protected function configure(): void
    {
        $this->addSshKeyOptions()
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'Public key line, or a file containing keys');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $site = $this->site($input);
            $key = $input->getOption('key');

            if (!is_string($key) || trim($key) === '') {
                throw new \RuntimeException('The --key option is required.');
            }

            $users = $this->users();
            $users->installSshKey($site['site_user'], trim($key));

            $io->success(sprintf('Key installed for %s (%s).', $site['site_user'], $site['domain']));
            $this->printKeys($io, $users, $site['site_user']);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function printKeys(SymfonyStyle $io, \OpenHosting\Site\LinuxUser $users, string $siteUser): void
    {
        $rows = [];

        foreach ($users->authorizedKeys($siteUser) as $line) {
            $rows[] = [\OpenHosting\Site\LinuxUser::fingerprint($line), $line];
        }

        $io->table(['Fingerprint', 'Key'], $rows);
    }
}

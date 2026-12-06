<?php

declare(strict_types=1);

namespace OpenHosting\Ohsite\Command;

use OpenHosting\Ohsite\SiteContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:info', description: 'Show the sites owned by this Linux account')]
final class SiteInfoCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Only show one domain');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $context = SiteContext::current();
            $domain = $input->getOption('domain');
            $sites = is_string($domain) && trim($domain) !== ''
                ? [$context->site(trim($domain))]
                : $context->sites();

            if ($sites === []) {
                $io->note('No site metadata is visible to this account.');

                return Command::SUCCESS;
            }

            $rows = [];

            foreach ($sites as $site) {
                $rows[] = [
                    (string) ($site['domain'] ?? ''),
                    (string) ($site['site_type'] ?? ''),
                    (string) ($site['document_root'] ?? ''),
                    isset($site['http3']) && $site['http3'] ? 'yes' : 'no',
                    (string) ($site['url'] ?? ''),
                ];
            }

            $io->table(['Domain', 'Type', 'Document root', 'HTTP/3', 'URL'], $rows);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

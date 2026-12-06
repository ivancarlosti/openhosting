<?php

declare(strict_types=1);

namespace OpenHosting\Ohsite\Command;

use OpenHosting\Ohsite\SiteContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'db:list', description: 'List the databases this account may export or import')]
final class DbListCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $context = SiteContext::current();
            $databases = $context->databases();

            if ($databases === []) {
                $io->note('No database credentials are visible to this account.');

                return Command::SUCCESS;
            }

            $io->table(['Database'], array_map(static fn (string $name): array => [$name], $databases));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Ohsite\Command;

use OpenHosting\Ohsite\SiteContext;
use OpenHosting\Support\DomainValidator;
use OpenHosting\System\SymfonyCommandRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'db:import', description: 'Import a SQL file into one of this account\'s databases')]
final class DbImportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Database name')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'SQL file to import');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $context = SiteContext::current();
            $name = $input->getOption('name');

            if (!is_string($name) || trim($name) === '') {
                throw new \RuntimeException('The --name option is required.');
            }

            $name = DomainValidator::assertDatabaseName(trim($name));
            $credentials = $context->credentialsPath($name);
            $file = $input->getOption('file');

            if (!is_string($file) || $file === '' || !is_file($file) || !is_readable($file)) {
                throw new \RuntimeException('The --file option must name a readable SQL file.');
            }

            $sql = file_get_contents($file);

            if ($sql === false) {
                throw new \RuntimeException(sprintf('Unable to read "%s".', $file));
            }

            $result = (new SymfonyCommandRunner(600, $context->home))->run(
                ['/usr/bin/mariadb', '--defaults-file=' . $credentials],
                $sql,
            );

            if (!$result->successful()) {
                throw new \RuntimeException(sprintf('mariadb import failed (%s).', $result->describe()));
            }

            $io->success(sprintf('Imported %s into %s.', $file, $name));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

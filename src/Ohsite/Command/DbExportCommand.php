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

#[AsCommand(name: 'db:export', description: 'Dump one of this account\'s databases')]
final class DbExportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Database name')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Output file (default: backups/<name>-<timestamp>.sql)');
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
            $path = is_string($file) && $file !== ''
                ? $file
                : $context->home . '/backups/' . $name . '-' . gmdate('Ymd\THis') . '.sql';
            $directory = dirname($path);

            if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Unable to create "%s".', $directory));
            }

            $runner = new SymfonyCommandRunner(workingDirectory: $context->home);
            $result = $runner->run([
                '/usr/bin/mariadb-dump',
                '--defaults-file=' . $credentials,
                '--single-transaction',
                '--quick',
                '--routines',
                '--databases',
                $name,
            ]);

            if (!$result->successful()) {
                throw new \RuntimeException(sprintf('mariadb-dump failed (%s).', $result->describe()));
            }

            if (@file_put_contents($path, $result->output) === false) {
                throw new \RuntimeException(sprintf('Unable to write "%s".', $path));
            }

            chmod($path, 0600);
            $io->success(sprintf('Exported %s to %s.', $name, $path));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

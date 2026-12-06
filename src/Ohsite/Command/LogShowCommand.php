<?php

declare(strict_types=1);

namespace OpenHosting\Ohsite\Command;

use OpenHosting\Ohsite\SiteContext;
use OpenHosting\System\SymfonyCommandRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'log:show', description: 'Show the access or error log of a site')]
final class LogShowCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site domain')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'access or error', 'access')
            ->addOption('lines', null, InputOption::VALUE_REQUIRED, 'Number of lines to show', '80');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $context = SiteContext::current();
            $domain = $input->getOption('domain');
            $type = $input->getOption('type');
            $lines = $input->getOption('lines');

            if (!is_string($domain) || trim($domain) === '') {
                throw new \RuntimeException('The --domain option is required.');
            }

            if (!is_string($type) || !in_array($type, ['access', 'error'], true)) {
                throw new \RuntimeException('--type must be access or error.');
            }

            if (!is_string($lines) || !ctype_digit($lines) || (int) $lines < 1 || (int) $lines > 1000) {
                throw new \RuntimeException('--lines must be between 1 and 1000.');
            }

            $path = $context->logPath(trim($domain), $type);

            if (!is_file($path)) {
                throw new \RuntimeException(sprintf('No %s log exists at %s.', $type, $path));
            }

            $result = (new SymfonyCommandRunner(30, $context->home))->run(['/usr/bin/tail', '-n', $lines, $path]);

            if (!$result->successful()) {
                throw new \RuntimeException($result->describe());
            }

            $output->write($result->output);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

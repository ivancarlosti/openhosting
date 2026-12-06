<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Cron\CronManager;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'cron:delete', description: 'Delete a managed site cron job')]
final class CronDeleteCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Cron job ID')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $id = $input->getOption('id');

            if (!is_string($id) || !ctype_digit($id)) {
                throw new RuntimeException('The --id option must be a number.');
            }

            $envFile = $input->getOption('env-file');
            $manager = CronManager::open(is_string($envFile) ? $envFile : null);

            if ($manager === null) {
                throw new RuntimeException('The panel database is not reachable; run "ohctl db:check".');
            }

            $job = $manager->find((int) $id);

            if ($job === null) {
                throw new RuntimeException(sprintf('No cron job #%s exists.', $id));
            }

            if ($input->getOption('force') !== true && !$io->confirm(sprintf('Delete cron job #%s (%s)?', $id, $job->expression), false)) {
                $io->writeln('Nothing was deleted.');

                return Command::SUCCESS;
            }

            $manager->delete((int) $id);
            $manager->recordEvent('cron.delete', sprintf('Cron job #%s deleted', $id), ['cron_id' => (int) $id]);
            $io->success(sprintf('Cron job #%s deleted.', $id));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

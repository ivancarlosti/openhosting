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

#[AsCommand(name: 'cron:add', description: 'Add a cron job that runs as a site user')]
final class CronAddCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site the job belongs to')
            ->addOption('schedule', null, InputOption::VALUE_REQUIRED, 'Cron expression', '0 4 * * *')
            ->addOption('command', null, InputOption::VALUE_REQUIRED, 'Command line to run')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'Label shown in the panel', '')
            ->addOption('disabled', null, InputOption::VALUE_NONE, 'Write the job disabled')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $manager = $this->manager($input);
            $domain = $this->required($input, 'domain');
            $schedule = $this->required($input, 'schedule');
            $command = $this->required($input, 'command');
            $description = $input->getOption('description');

            $job = $manager->add(
                $domain,
                $schedule,
                $command,
                is_string($description) ? $description : '',
                $input->getOption('disabled') !== true,
            );
            $manager->recordEvent('cron.add', sprintf('Cron job #%d added for %s', $job->id, $domain), [
                'domain' => $domain,
                'cron_id' => $job->id,
            ]);

            $io->table(['Setting', 'Value'], [
                ['ID', (string) $job->id],
                ['Site', $job->siteDomain ?? $domain],
                ['User', $job->siteUser ?? '(unknown)'],
                ['Schedule', $job->expression],
                ['Command', $job->command],
                ['File', $job->filePath],
            ]);
            $io->success('Cron job installed.');

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function manager(InputInterface $input): CronManager
    {
        $envFile = $input->getOption('env-file');
        $manager = CronManager::open(is_string($envFile) ? $envFile : null);

        if ($manager === null) {
            throw new RuntimeException('The panel database is not reachable; run "ohctl db:check".');
        }

        return $manager;
    }

    private function required(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }
}

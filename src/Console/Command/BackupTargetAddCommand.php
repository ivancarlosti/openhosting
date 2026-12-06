<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Backup\BackupManager;
use OpenHosting\Support\CronExpression;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'backup:target:add', description: 'Add an rclone backup target')]
final class BackupTargetAddCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Target name')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Provider label (s3, b2, r2, sftp, webdav, ...)', 'custom')
            ->addOption('remote', null, InputOption::VALUE_REQUIRED, 'rclone remote name from rclone config')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Path inside the remote', '')
            ->addOption('schedule', null, InputOption::VALUE_REQUIRED, 'Cron expression', '0 4 * * *')
            ->addOption('retention-days', null, InputOption::VALUE_REQUIRED, 'Days to keep', '7')
            ->addOption('disabled', null, InputOption::VALUE_NONE, 'Create the target disabled')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $retention = $input->getOption('retention-days');

            if (!is_string($retention) || !ctype_digit($retention)) {
                throw new RuntimeException('--retention-days must be a number.');
            }

            $schedule = (string) $this->required($input, 'schedule');
            CronExpression::parse($schedule);

            $manager = $this->manager($input);
            $target = $manager->addTarget(
                (string) $this->required($input, 'name'),
                (string) ($input->getOption('provider') ?? 'custom'),
                (string) $this->required($input, 'remote'),
                (string) ($input->getOption('path') ?? ''),
                $schedule,
                (int) $retention,
                $input->getOption('disabled') !== true,
            );

            $io->success(sprintf('Backup target %s created (%s).', $target->name, $target->destination()));
            $io->note('Credentials live in /root/.config/rclone/rclone.conf; test with "ohctl backup:test".');

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function required(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    private function manager(InputInterface $input): BackupManager
    {
        $envFile = $input->getOption('env-file');
        $manager = BackupManager::open(is_string($envFile) ? $envFile : null);

        if ($manager === null) {
            throw new RuntimeException('The panel database is not reachable; run "ohctl db:check" and fix /opt/openhosting/shared/.env.');
        }

        return $manager;
    }
}

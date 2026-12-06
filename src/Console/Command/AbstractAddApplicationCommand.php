<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use InvalidArgumentException;
use OpenHosting\Site\PortAllocator;
use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteProvisioner;
use OpenHosting\Site\SiteType;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Node.js and Python sites only differ in their default command; the unit,
 * reverse-proxy vhost, port allocation and user handling are identical.
 */
abstract class AbstractAddApplicationCommand extends AbstractAddSiteCommand
{
    abstract protected function siteType(): string;

    abstract protected function defaultCommand(): string;

    protected function addApplicationOptions(): void
    {
        $this->addCommonOptions()
            ->addOption('app-port', null, InputOption::VALUE_REQUIRED, 'Loopback port the application listens on (default: first free in 3000-3999)')
            ->addOption('app-command', null, InputOption::VALUE_REQUIRED, 'Command systemd runs, for example "/usr/bin/node index.js"');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $values = $this->commonValues($input);
            $repository = $this->ensureRepository($input, $io);
            $reserved = $repository?->usedAppPorts() ?? [];
            $allocator = new PortAllocator(first: 3000, last: 3999);
            $appPort = $this->port($input, $allocator, $reserved);
            $appCommand = SiteProvisioner::assertAppCommand(
                $this->stringOrDefault($input, 'app-command', $this->defaultCommand()),
            );

            $io->section(sprintf('Adding the %s site %s', SiteType::label($this->siteType()), $values['domain']));

            $status = SiteFactory::create()->apply($values + [
                'siteType' => $this->siteType(),
                'appPort' => $appPort,
                'appCommand' => $appCommand,
            ], static function (string $message) use ($io): void {
                $io->writeln('  ' . $message);
            });

            if ($repository !== null) {
                $this->persist($repository, $status);
            }

            $this->report($io, $status, $values['password'] !== null || $values['sshKeys'] !== []);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            return $this->fail($io, $exception);
        }
    }

    /**
     * @param list<int> $reserved
     */
    private function port(InputInterface $input, PortAllocator $allocator, array $reserved): int
    {
        $value = $input->getOption('app-port');

        if ($value === null || $value === '') {
            return $allocator->allocate($reserved);
        }

        if (!is_string($value) || !ctype_digit($value)) {
            throw new InvalidArgumentException('The --app-port option must be a number.');
        }

        $port = (int) $value;

        if (!$allocator->isAvailable($port, $reserved)) {
            throw new InvalidArgumentException(sprintf('Port %d is already taken; choose another one.', $port));
        }

        return $port;
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteFactory;
use OpenHosting\Site\SiteType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:add:static', description: 'Add a static site served directly by nginx')]
final class SiteAddStaticCommand extends AbstractAddSiteCommand
{
    protected function configure(): void
    {
        $this->addCommonOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $values = $this->commonValues($input);
            $repository = $this->ensureRepository($input, $io);

            $io->section(sprintf('Adding the static site %s', $values['domain']));

            $status = SiteFactory::create()->apply($values + ['siteType' => SiteType::STATIC], $this->logger($io));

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
     * @return callable(string): void
     */
    private function logger(SymfonyStyle $io): callable
    {
        return static function (string $message) use ($io): void {
            $io->writeln('  ' . $message);
        };
    }
}

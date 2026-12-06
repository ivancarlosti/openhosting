<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Site\SiteFactory;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:vhost:save', description: 'Replace a site vhost after nginx accepts it')]
final class SiteVhostSaveCommand extends AbstractSiteCommand
{
    protected function configure(): void
    {
        $this
            ->addSiteOptions()
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Read the new vhost from this file instead of stdin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);
            $file = $input->getOption('file');

            if (is_string($file) && $file !== '') {
                if (!is_file($file) || !is_readable($file)) {
                    throw new RuntimeException(sprintf('Cannot read "%s".', $file));
                }

                $contents = (string) file_get_contents($file);
            } else {
                $contents = stream_get_contents(STDIN);

                if ($contents === false) {
                    throw new RuntimeException('Unable to read the vhost from stdin.');
                }
            }

            SiteFactory::create()->replaceVhost($site->domain, $contents, $this->logger($io));
            $repository->recordEvent('site.vhost.save', sprintf('Vhost of %s replaced by hand', $site->domain), [
                'domain' => $site->domain,
            ]);
            $io->success(sprintf('Vhost of %s saved and nginx reloaded.', $site->domain));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

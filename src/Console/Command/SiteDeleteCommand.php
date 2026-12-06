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

#[AsCommand(
    name: 'site:delete',
    description: 'Delete a PHP site: vhost, pool, enabled link and, optionally, the site user with its files',
)]
final class SiteDeleteCommand extends AbstractSiteCommand
{
    protected function configure(): void
    {
        $this
            ->addSiteOptions()
            ->addOption('delete-site-user', null, InputOption::VALUE_NONE, 'Also delete the site user and the files it owns in its home directory')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $repository = $this->repository($input);
            $site = $this->site($input, $repository);
            $deleteSiteUser = $input->getOption('delete-site-user') === true;
            $sharedBy = $repository->countForSiteUser($site->siteUser);

            if ($deleteSiteUser && $sharedBy > 1) {
                // The home directory belongs to the account, not to one site.
                throw new RuntimeException(sprintf(
                    'The site user "%s" also owns %d other site(s); delete those first, or delete %s without --delete-site-user.',
                    $site->siteUser,
                    $sharedBy - 1,
                    $site->domain,
                ));
            }

            $io->section(sprintf('Deleting %s', $site->domain));
            $io->listing([
                $site->isPhp()
                    ? sprintf('Vhost and PHP %s pool of %s', $site->phpVersion ?? '(unset)', $site->domain)
                    : sprintf('Vhost and application unit of %s', $site->domain),
                sprintf('The nginx link that serves %s', $site->domain),
                $deleteSiteUser
                    ? sprintf('The site user "%s" and the files it owns under /home/%s', $site->siteUser, $site->siteUser)
                    : sprintf('Files under /home/%s are kept, and so is the site user "%s"', $site->siteUser, $site->siteUser),
            ]);

            if ($input->getOption('force') !== true && !$io->confirm(sprintf('Delete the site %s?', $site->domain), false)) {
                $io->writeln('Nothing was deleted.');

                return Command::SUCCESS;
            }

            SiteFactory::create()->remove(
                $site->domain,
                $site->phpVersion,
                $site->siteUser,
                $deleteSiteUser,
                $this->logger($io),
            );

            // The row goes last: while the files still exist the panel should
            // still list the site, so a failed delete leaves something to retry.
            $repository->delete($site->domain);
            $repository->recordEvent(
                'site.delete',
                sprintf('Site %s deleted', $site->domain),
                [
                    'domain' => $site->domain,
                    'site_user' => $site->siteUser,
                    'site_user_deleted' => $deleteSiteUser,
                    'php_version' => $site->phpVersion,
                ],
            );

            $io->success(sprintf(
                'The site %s was deleted%s.',
                $site->domain,
                $deleteSiteUser ? sprintf(' together with the site user "%s"', $site->siteUser) : '; the site user was kept',
            ));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}

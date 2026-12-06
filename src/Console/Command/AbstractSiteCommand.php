<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use InvalidArgumentException;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Site\SiteSummary;
use OpenHosting\Support\DomainValidator;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shared plumbing for the commands that act on a site that already exists.
 *
 * All of them start by reading the `sites` row, and a missing row is an error,
 * not a warning. A command that guessed the pool port or the PHP version of a
 * site would rewrite a pool that php-fpm is not serving, and the operator would
 * find out only when the site stopped answering.
 */
abstract class AbstractSiteCommand extends Command
{
    /**
     * Adds `--domain` and `--env-file`; call from `configure()`.
     */
    protected function addSiteOptions(): static
    {
        $this->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Site domain, for example example.com')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Path to the .env file');

        return $this;
    }

    protected function repository(InputInterface $input): SiteRepository
    {
        $envFile = $input->getOption('env-file');
        $repository = SiteRepository::open(is_string($envFile) ? $envFile : null);

        if ($repository === null) {
            throw new RuntimeException(
                'The panel database is not reachable, so the site row cannot be read; '
                . 'fix /opt/openhosting/shared/.env and retry.',
            );
        }

        return $repository;
    }

    /**
     * The stored row of `--domain`, or an exception naming the command that
     * creates it.
     */
    protected function site(InputInterface $input, SiteRepository $repository): SiteSummary
    {
        $domain = DomainValidator::assertDomain($this->requiredString($input, 'domain'));
        $site = $repository->find($domain);

        if ($site === null) {
            throw new RuntimeException(sprintf(
                'No site "%s" is stored in the panel database; add it with "ohctl site:add:php" first.',
                $domain,
            ));
        }

        return $site;
    }

    protected function requiredString(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }

    protected function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return callable(string): void
     */
    protected function logger(SymfonyStyle $io): callable
    {
        return static function (string $message) use ($io): void {
            $io->writeln('  ' . $message);
        };
    }

    /**
     * @return array<string, string>
     */
    protected function row(SiteSummary $site): array
    {
        return [
            'Site user' => $site->siteUser,
            'Document root' => $site->documentRoot(),
            'PHP' => $site->phpVersion,
            'Pool port' => $site->phpFpmPort === null ? '(not stored)' : '127.0.0.1:' . $site->phpFpmPort,
            'HTTP/3' => $site->http3 ? 'enabled' : 'disabled',
            'Status' => $site->status,
            'URL' => $site->url(),
        ];
    }
}

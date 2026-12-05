<?php

declare(strict_types=1);

namespace OpenHosting\Console\Command;

use OpenHosting\Nginx\VhostRenderer;
use OpenHosting\Support\DomainValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'site:render', description: 'Render a site vhost from a template without touching nginx')]
final class SiteRenderCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Primary domain of the site')
            ->addOption('site-user', null, InputOption::VALUE_REQUIRED, 'Linux user that owns the site (default: derived from the domain)')
            ->addOption('root', null, InputOption::VALUE_REQUIRED, 'Document root, for example /home/acme/htdocs/acme.com')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'PHP version (8.2 - 8.6)', DomainValidator::DEFAULT_PHP)
            ->addOption('php-fpm-port', null, InputOption::VALUE_REQUIRED, 'Port of the site PHP-FPM pool', '9000')
            ->addOption('root-directory', null, InputOption::VALUE_REQUIRED, 'Public directory inside the root', 'public')
            ->addOption('template', null, InputOption::VALUE_REQUIRED, 'Template path below resources/vhosts', 'php/generic.tpl')
            ->addOption('no-http3', null, InputOption::VALUE_NONE, 'Render the vhost with HTTP/3 disabled');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $domain = DomainValidator::assertDomain($this->requiredString($input, 'domain'));
            $siteUser = $this->siteUser($input, $domain);
            $root = $this->requiredString($input, 'root');
            $phpVersion = $this->requiredString($input, 'php');
            $phpFpmPort = $this->requiredString($input, 'php-fpm-port');
            $rootDirectory = $this->requiredString($input, 'root-directory');
            $template = $this->requiredString($input, 'template');

            $renderer = new VhostRenderer(dirname(__DIR__, 3) . '/resources/vhosts');

            $vhost = $renderer->renderPhpSite([
                'domain' => $domain,
                'siteUser' => $siteUser,
                'root' => rtrim($root, '/') . '/' . trim($rootDirectory, '/'),
                'phpVersion' => $phpVersion,
                'phpFpmPort' => $phpFpmPort,
                'rootDirectory' => $rootDirectory,
                'http3' => $input->getOption('no-http3') !== true,
                'altSvc' => $input->getOption('no-http3') !== true,
                'template' => $template,
            ]);

            $output->write($vhost);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function siteUser(InputInterface $input, string $domain): string
    {
        $value = $input->getOption('site-user');

        if (!is_string($value) || trim($value) === '') {
            return DomainValidator::siteUserFromDomain($domain);
        }

        return DomainValidator::assertSiteUser(trim($value));
    }

    private function requiredString(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The --%s option is required.', $name));
        }

        return trim($value);
    }
}

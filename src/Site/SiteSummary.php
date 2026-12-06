<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Support\DomainValidator;

/**
 * One `sites` row as the panel reads it.
 *
 * The CLI is the writer (`site:add:php`, `site:update:php`, ...) and the panel
 * is the reader, so this value object only carries what a row can hold. Paths
 * are derived instead of stored: `/home/<site-user>/htdocs/<domain>/<root>` is
 * the layout `LinuxUser::createSkeleton()` creates, and deriving it keeps the
 * two from drifting apart.
 */
final class SiteSummary
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_MAINTENANCE = 'maintenance';

    public function __construct(
        public readonly string $domain,
        public readonly string $siteUser,
        public readonly string $siteType = 'php',
        public readonly ?string $phpVersion = DomainValidator::DEFAULT_PHP,
        public readonly string $rootDirectory = DomainValidator::DEFAULT_ROOT_DIRECTORY,
        public readonly ?int $phpFpmPort = null,
        public readonly bool $http3 = true,
        public readonly string $status = self::STATUS_ACTIVE,
        public readonly ?string $createdAt = null,
        public readonly ?int $appPort = null,
        public readonly ?string $appCommand = null,
        public readonly ?string $reverseProxyUrl = null,
    ) {
    }

    public function isPhp(): bool
    {
        return $this->siteType === 'php' || $this->siteType === 'wordpress';
    }

    public function isApplication(): bool
    {
        return $this->siteType === 'nodejs' || $this->siteType === 'python';
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    public function documentRoot(string $homeBase = '/home'): string
    {
        return sprintf(
            '%s/%s/htdocs/%s/%s',
            rtrim($homeBase, '/'),
            $this->siteUser,
            $this->domain,
            $this->rootDirectory,
        );
    }

    public function url(): string
    {
        return 'https://' . $this->domain;
    }

    /**
     * Everything `site.html.twig` and `sites.html.twig` display.
     *
     * @return array{
     *     domain: string,
     *     site_user: string,
     *     site_type: string,
     *     php_version: string|null,
     *     root_directory: string,
     *     php_fpm_port: int|null,
     *     http3: bool,
     *     status: string,
     *     document_root: string,
     *     url: string,
     *     created_at: string|null,
     *     app_port: int|null,
     *     app_command: string|null,
     *     reverse_proxy_url: string|null
     * }
     */
    public function toContext(string $homeBase = '/home'): array
    {
        return [
            'domain' => $this->domain,
            'site_user' => $this->siteUser,
            'site_type' => $this->siteType,
            'php_version' => $this->phpVersion,
            'root_directory' => $this->rootDirectory,
            'php_fpm_port' => $this->phpFpmPort,
            'http3' => $this->http3,
            'status' => $this->status,
            'document_root' => $this->documentRoot($homeBase),
            'url' => $this->url(),
            'created_at' => $this->createdAt,
            'app_port' => $this->appPort,
            'app_command' => $this->appCommand,
            'reverse_proxy_url' => $this->reverseProxyUrl,
        ];
    }
}

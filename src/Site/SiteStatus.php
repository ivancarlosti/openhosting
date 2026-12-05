<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\Nginx\Nginx;

/**
 * What `site:add:*` reports: the account, the pool, the document root and
 * whether nginx actually loaded the vhost it was given.
 */
final class SiteStatus
{
    public function __construct(
        public readonly string $domain,
        public readonly string $siteUser,
        public readonly bool $userCreated,
        public readonly string $documentRoot,
        public readonly string $phpVersion,
        public readonly int $phpFpmPort,
        public readonly string $poolPath,
        public readonly string $vhostPath,
        public readonly bool $vhostEnabled,
        public readonly bool $loaded,
        public readonly string $enabledDirectory = Nginx::SITES_ENABLED_DIRECTORY,
    ) {
    }

    public function url(): string
    {
        return 'https://' . $this->domain;
    }

    public function isActive(): bool
    {
        return $this->vhostEnabled && $this->loaded;
    }
}

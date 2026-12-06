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
        public readonly ?string $phpVersion = null,
        public readonly ?int $phpFpmPort = null,
        public readonly ?string $poolPath = null,
        public readonly ?string $vhostPath = null,
        public readonly bool $vhostEnabled = false,
        public readonly bool $loaded = false,
        public readonly string $enabledDirectory = Nginx::SITES_ENABLED_DIRECTORY,
        /**
         * Whether the vhost that was written really contains the QUIC listeners.
         * `$requestedHttp3` is not enough: a build without a loaded http_v3
         * module makes provisioning retry without HTTP/3, and the database must
         * describe what nginx serves rather than what the operator asked for.
         */
        public readonly bool $http3 = true,
        public readonly string $siteType = 'php',
        public readonly ?int $appPort = null,
        public readonly ?string $appCommand = null,
        public readonly ?string $reverseProxyUrl = null,
        public readonly ?string $systemdUnit = null,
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

    public function url(): string
    {
        return 'https://' . $this->domain;
    }

    public function isActive(): bool
    {
        return $this->vhostEnabled && $this->loaded;
    }
}

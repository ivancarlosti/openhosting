<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use OpenHosting\Nginx\Nginx;

/**
 * What `panel:domain:show` reports: the file on disk, whether nginx actually
 * loaded it, and what the certificate looks like.
 */
final class PanelDomainStatus
{
    public function __construct(
        public readonly string $domain,
        public readonly string $vhostPath,
        public readonly bool $vhostPresent,
        public readonly bool $vhostEnabled,
        public readonly bool $loaded,
        public readonly ?string $certificateType,
        public readonly ?string $issuer,
        public readonly ?string $notAfter,
        public readonly string $enabledDirectory = Nginx::SITES_ENABLED_DIRECTORY,
    ) {
    }

    public function url(): string
    {
        return 'https://' . $this->domain;
    }

    public function isActive(): bool
    {
        return $this->vhostPresent && $this->vhostEnabled && $this->loaded;
    }
}

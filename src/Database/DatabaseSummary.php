<?php

declare(strict_types=1);

namespace OpenHosting\Database;

/**
 * One database attached to a site, as the CLI and the panel display it.
 */
final class DatabaseSummary
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?string $siteDomain,
        public readonly ?string $username = null,
        public readonly ?string $host = null,
        public readonly ?string $createdAt = null,
    ) {
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     site_domain: string|null,
     *     username: string|null,
     *     host: string|null,
     *     created_at: string|null
     * }
     */
    public function toContext(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'site_domain' => $this->siteDomain,
            'username' => $this->username,
            'host' => $this->host,
            'created_at' => $this->createdAt,
        ];
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Cron;

/**
 * One row of `cron_jobs` as the panel and the CLI display it.
 */
final class CronJob
{
    public function __construct(
        public readonly int $id,
        public readonly ?int $siteId,
        public readonly ?string $siteDomain,
        public readonly ?string $siteUser,
        public readonly string $expression,
        public readonly string $command,
        public readonly string $description,
        public readonly bool $enabled,
        public readonly string $filePath,
        public readonly ?string $createdAt = null,
    ) {
    }

    /**
     * @return array{
     *     id: int,
     *     site_domain: string|null,
     *     site_user: string|null,
     *     expression: string,
     *     command: string,
     *     description: string,
     *     enabled: bool,
     *     file: string,
     *     created_at: string|null
     * }
     */
    public function toContext(): array
    {
        return [
            'id' => $this->id,
            'site_domain' => $this->siteDomain,
            'site_user' => $this->siteUser,
            'expression' => $this->expression,
            'command' => $this->command,
            'description' => $this->description,
            'enabled' => $this->enabled,
            'file' => $this->filePath,
            'created_at' => $this->createdAt,
        ];
    }
}

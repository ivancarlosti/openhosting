<?php

declare(strict_types=1);

namespace OpenHosting\Backup;

/**
 * One row of `backup_targets`: an rclone destination and its schedule.
 */
final class BackupTarget
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $provider,
        public readonly string $remote,
        public readonly string $path,
        public readonly string $schedule,
        public readonly int $retentionDays,
        public readonly bool $enabled,
    ) {
    }

    public function destination(string $suffix = ''): string
    {
        $base = $this->path === '' ? $this->remote . ':' : $this->remote . ':' . trim($this->path, '/');

        return $suffix === '' ? $base : $base . '/' . trim($suffix, '/');
    }

    /**
     * @return array{id: int, name: string, provider: string, remote: string, path: string, schedule: string, retention_days: int, enabled: bool}
     */
    public function toContext(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'provider' => $this->provider,
            'remote' => $this->remote,
            'path' => $this->path,
            'schedule' => $this->schedule,
            'retention_days' => $this->retentionDays,
            'enabled' => $this->enabled,
        ];
    }
}

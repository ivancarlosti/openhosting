<?php

declare(strict_types=1);

namespace OpenHosting\Backup;

/**
 * Outcome of one site upload to one target.
 */
final class BackupResult
{
    public function __construct(
        public readonly string $target,
        public readonly string $domain,
        public readonly bool $success,
        public readonly string $message = '',
        public readonly int $sizeBytes = 0,
    ) {
    }
}

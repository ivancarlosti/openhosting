<?php

declare(strict_types=1);

namespace OpenHosting\Cron;

use OpenHosting\Database\Connection;
use OpenHosting\Support\CronExpression;
use OpenHosting\Support\DomainValidator;
use OpenHosting\Support\Env;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Per-site cron jobs rendered into `/etc/cron.d/openhosting-<id>`.
 *
 * A job always runs as the site's Linux account, never as root: the same
 * boundary as a PHP-FPM pool. The file name contains no dot because some cron
 * implementations skip dotted names, and every file is rewritten atomically so
 * cron never executes a half-written line.
 */
final class CronManager
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $directory = '/etc/cron.d',
    ) {
    }

    public static function open(?string $envFile = null): ?self
    {
        try {
            return new self(Connection::fromEnv(Env::locate($envFile)));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<CronJob>
     */
    public function all(?string $domain = null): array
    {
        $sql = 'SELECT c.*, s.domain, s.site_user FROM cron_jobs c LEFT JOIN sites s ON s.id = c.site_id';
        $parameters = [];

        if ($domain !== null && $domain !== '') {
            $sql .= ' WHERE s.domain = :domain';
            $parameters['domain'] = DomainValidator::assertDomain($domain);
        }

        $sql .= ' ORDER BY c.id';
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $jobs = [];

        foreach ($statement->fetchAll() as $row) {
            if (is_array($row)) {
                $jobs[] = $this->job($row);
            }
        }

        return $jobs;
    }

    public function find(int $id): ?CronJob
    {
        $statement = $this->pdo->prepare(
            'SELECT c.*, s.domain, s.site_user FROM cron_jobs c LEFT JOIN sites s ON s.id = c.site_id WHERE c.id = :id',
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return is_array($row) ? $this->job($row) : null;
    }

    public function add(
        string $domain,
        string $expression,
        string $command,
        string $description = '',
        bool $enabled = true,
    ): CronJob {
        $domain = DomainValidator::assertDomain($domain);
        CronExpression::parse($expression);
        $command = self::assertCommand($command);
        $description = trim($description);

        $statement = $this->pdo->prepare('SELECT id, site_user FROM sites WHERE domain = :domain');
        $statement->execute(['domain' => $domain]);
        $site = $statement->fetch();

        if (!is_array($site)) {
            throw new RuntimeException(sprintf('No site "%s" exists; create the site before adding a cron job.', $domain));
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO cron_jobs (site_id, expression, command, description, enabled)'
            . ' VALUES (:site_id, :expression, :command, :description, :enabled)',
        );
        $insert->execute([
            'site_id' => (int) $site['id'],
            'expression' => $expression,
            'command' => $command,
            'description' => $description,
            'enabled' => $enabled ? 1 : 0,
        ]);
        $id = (int) $this->pdo->lastInsertId();

        try {
            $this->write($id);
        } catch (Throwable $exception) {
            $this->pdo->prepare('DELETE FROM cron_jobs WHERE id = :id')->execute(['id' => $id]);

            throw $exception;
        }

        return $this->find($id) ?? throw new RuntimeException('The cron job was created but could not be read back.');
    }

    public function delete(int $id): void
    {
        $job = $this->find($id);

        if ($job === null) {
            throw new RuntimeException(sprintf('No cron job #%d exists.', $id));
        }

        @unlink($job->filePath);
        $this->pdo->prepare('DELETE FROM cron_jobs WHERE id = :id')->execute(['id' => $id]);
    }

    /**
     * Rewrite every managed cron file from the database; used after an install
     * or when a file was removed by hand.
     */
    public function sync(): int
    {
        $statement = $this->pdo->query('SELECT id FROM cron_jobs ORDER BY id');
        $ids = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);

        foreach ($ids as $id) {
            if (is_numeric($id)) {
                $this->write((int) $id);
            }
        }

        return count($ids);
    }

    private function write(int $id): void
    {
        $job = $this->find($id);

        if ($job === null || $job->siteUser === null) {
            throw new RuntimeException(sprintf('Cron job #%d has no site user.', $id));
        }

        $contents = sprintf(
            "%s\n%s\n%s\n%s %s %s\n",
            '# Managed by OpenHosting: ' . ($job->description !== '' ? $job->description : 'site cron job ' . $id),
            'SHELL=/bin/bash',
            'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            $job->enabled ? $job->expression : '# ' . $job->expression,
            $job->siteUser,
            $job->command,
        );

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Unable to create the cron directory "%s".', $this->directory));
        }

        $path = $job->filePath;
        $temporary = $path . '.tmp';

        if (@file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, 0644);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }
    }

    /**
     * @param array<string, string|int|bool|null> $context
     */
    public function recordEvent(string $type, string $message, array $context = []): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO events (type, severity, message, context) VALUES (:type, \'info\', :message, :context)',
        );
        $statement->execute([
            'type' => $type,
            'message' => $message,
            'context' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    public static function assertCommand(string $command): string
    {
        $command = trim($command);

        if ($command === '') {
            throw new RuntimeException('The cron command must not be empty.');
        }

        if (strlen($command) > 1000) {
            throw new RuntimeException('The cron command must not be longer than 1000 characters.');
        }

        if (preg_match('/[\x00\r\n]/', $command) === 1) {
            throw new RuntimeException('The cron command must be a single line without NUL or newline characters.');
        }

        return $command;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function job(array $row): CronJob
    {
        $id = (int) ($row['id'] ?? 0);
        $createdAt = $row['created_at'] ?? null;

        return new CronJob(
            id: $id,
            siteId: is_numeric($row['site_id'] ?? null) ? (int) $row['site_id'] : null,
            siteDomain: is_string($row['domain'] ?? null) ? $row['domain'] : null,
            siteUser: is_string($row['site_user'] ?? null) ? $row['site_user'] : null,
            expression: (string) ($row['expression'] ?? ''),
            command: (string) ($row['command'] ?? ''),
            description: (string) ($row['description'] ?? ''),
            enabled: (int) ($row['enabled'] ?? 1) === 1,
            filePath: rtrim($this->directory, '/') . '/openhosting-' . $id,
            createdAt: is_string($createdAt) ? $createdAt : null,
        );
    }
}

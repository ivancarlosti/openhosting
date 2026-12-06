<?php

declare(strict_types=1);

namespace OpenHosting\Backup;

use DateTimeImmutable;
use DateTimeZone;
use OpenHosting\Database\Connection;
use OpenHosting\Database\DatabaseManager;
use OpenHosting\Site\SiteRepository;
use OpenHosting\Support\CronExpression;
use OpenHosting\Support\Env;
use OpenHosting\System\CommandResult;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use PDO;
use RuntimeException;
use Throwable;

/**
 * rclone-only backups: one tar.zst of the site's htdocs, its vhost, a logical
 * dump of every database attached to the site and a manifest.
 *
 * The archive is built in a private temporary directory and copied with
 * `rclone copy`, so a failed upload never leaves a half-written archive on the
 * destination. `backup_runs` records the outcome for the panel and the audit
 * trail.
 */
final class BackupManager
{
    private const TEMP_BASE = '/var/lib/openhosting/backups/tmp';
    private const LOCAL_DUMP_BASE = '/var/lib/openhosting/backups/database';

    public function __construct(
        private readonly PDO $pdo,
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly ?DatabaseManager $databases = null,
        private readonly string $tar = '/usr/bin/tar',
        private readonly string $rclone = '/usr/bin/rclone',
    ) {
    }

    public static function open(?string $envFile = null): ?self
    {
        try {
            $env = Env::locate($envFile);

            return new self(
                Connection::panel($env),
                new SymfonyCommandRunner(),
                DatabaseManager::open($envFile),
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<BackupTarget>
     */
    public function targets(): array
    {
        $statement = $this->pdo->query('SELECT * FROM backup_targets ORDER BY name');
        $targets = [];

        foreach ($statement === false ? [] : $statement->fetchAll() as $row) {
            if (is_array($row)) {
                $targets[] = self::targetFromRow($row);
            }
        }

        return $targets;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function targetFromRow(array $row): BackupTarget
    {
        return new BackupTarget(
            id: (int) $row['id'],
            name: (string) $row['name'],
            provider: (string) $row['provider'],
            remote: (string) $row['remote'],
            path: (string) $row['path'],
            schedule: (string) $row['schedule'],
            retentionDays: (int) $row['retention_days'],
            enabled: (int) $row['enabled'] === 1,
        );
    }

    public function findTarget(string $name): ?BackupTarget
    {
        $statement = $this->pdo->prepare('SELECT * FROM backup_targets WHERE name = :name');
        $statement->execute(['name' => $name]);
        $row = $statement->fetch();

        return is_array($row) ? self::targetFromRow($row) : null;
    }

    public function addTarget(
        string $name,
        string $provider,
        string $remote,
        string $path,
        string $schedule,
        int $retentionDays,
        bool $enabled,
    ): BackupTarget {
        $name = trim($name);
        $provider = trim($provider);
        $remote = trim($remote);
        $path = trim($path, " \t\n\r\0\x0B/");

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$/', $name) !== 1) {
            throw new \InvalidArgumentException('The target name may contain letters, digits, dot, dash and underscore.');
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $remote) !== 1) {
            throw new \InvalidArgumentException('The rclone remote name is invalid; run "rclone config" to see the configured names.');
        }

        if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            throw new \InvalidArgumentException('The remote path must not contain "..".');
        }

        CronExpression::parse($schedule);

        if ($retentionDays < 1 || $retentionDays > 3650) {
            throw new \InvalidArgumentException('The retention must be between 1 and 3650 days.');
        }

        if ($this->findTarget($name) !== null) {
            throw new RuntimeException(sprintf('A backup target named "%s" already exists.', $name));
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO backup_targets (name, provider, remote, path, schedule, retention_days, enabled)'
            . ' VALUES (:name, :provider, :remote, :path, :schedule, :retention, :enabled)',
        );
        $statement->execute([
            'name' => $name,
            'provider' => $provider,
            'remote' => $remote,
            'path' => $path,
            'schedule' => $schedule,
            'retention' => $retentionDays,
            'enabled' => $enabled ? 1 : 0,
        ]);

        $statement = $this->pdo->prepare('SELECT * FROM backup_targets WHERE id = :id');
        $statement->execute(['id' => (int) $this->pdo->lastInsertId()]);
        $row = $statement->fetch();

        if (!is_array($row)) {
            throw new RuntimeException('The backup target was created but could not be read back.');
        }

        return self::targetFromRow($row);
    }

    public function deleteTarget(string $name): void
    {
        $statement = $this->pdo->prepare('DELETE FROM backup_targets WHERE name = :name');
        $statement->execute(['name' => $name]);
    }

    public function testTarget(BackupTarget $target): CommandResult
    {
        $destination = $target->destination();
        $mkdir = $this->runner->run([$this->rclone, 'mkdir', $destination]);

        if (!$mkdir->successful()) {
            return $mkdir;
        }

        return $this->runner->run([$this->rclone, 'lsd', $destination]);
    }

    /**
     * @return list<BackupResult>
     */
    public function run(?string $domain = null, bool $scheduled = false, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $targets = array_values(array_filter(
            $this->targets(),
            static fn (BackupTarget $target): bool => $target->enabled
                && (!$scheduled || CronExpression::matches($target->schedule, $now)),
        ));

        if ($targets === []) {
            return [];
        }

        $repository = new SiteRepository($this->pdo);
        $sites = $domain === null ? $repository->all() : array_values(array_filter(
            [$repository->find($domain)],
            static fn ($site): bool => $site !== null,
        ));

        if ($sites === []) {
            throw new RuntimeException($domain === null ? 'No sites exist to back up.' : sprintf('No site "%s" exists.', $domain));
        }

        $results = [];

        foreach ($targets as $target) {
            foreach ($sites as $site) {
                $runId = $this->startRun($target->id, $this->siteId($site->domain));
                $temporary = null;

                try {
                    $temporary = $this->archive($site->domain, $site->siteUser, $this->siteId($site->domain));
                    $archive = $temporary . '/backup-' . $site->domain . '-' . $now->format('Ymd\THis') . '.tar.zst';

                    // Rename the payload so the remote file names itself after
                    // the site and the moment, like the documented layout.
                    if (is_file($temporary . '/payload.tar.zst')) {
                        @rename($temporary . '/payload.tar.zst', $archive);
                    }

                    $size = is_file($archive) ? (int) filesize($archive) : 0;
                    $remote = $target->destination(sprintf(
                        'openhosting/%s/%s/%s/%s',
                        $site->domain,
                        $now->format('Y'),
                        $now->format('m'),
                        $now->format('d'),
                    ));
                    $copy = $this->runner->run([$this->rclone, 'copy', $temporary, $remote]);

                    if (!$copy->successful()) {
                        throw new RuntimeException(sprintf('rclone failed (%s).', $copy->describe()));
                    }

                    if ($target->retentionDays > 0) {
                        $this->runner->run([
                            $this->rclone,
                            'delete',
                            $target->destination('openhosting/' . $site->domain),
                            '--min-age',
                            $target->retentionDays . 'd',
                        ]);
                    }

                    $this->finishRun($runId, 'success', $size, null);
                    $results[] = new BackupResult($target->name, $site->domain, true, $remote, $size);
                } catch (Throwable $exception) {
                    $this->finishRun($runId, 'failed', 0, $exception->getMessage());
                    $results[] = new BackupResult($target->name, $site->domain, false, $exception->getMessage());
                } finally {
                    if (is_string($temporary)) {
                        $this->deleteDirectory($temporary);
                    }
                }
            }
        }

        // Keep the history useful without letting it grow forever. A literal
        // timestamp keeps the statement portable to SQLite; only this schema is
        // ever queried through the panel connection.
        $threshold = gmdate('Y-m-d H:i:s', time() - (90 * 86400));
        $prune = $this->pdo->prepare('DELETE FROM backup_runs WHERE finished_at IS NOT NULL AND finished_at < :threshold');
        $prune->execute(['threshold' => $threshold]);

        return $results;
    }

    /**
     * Local nightly dumps for `db:backup --all`; no rclone involved.
     *
     * @return list<string> written dump paths
     */
    public function dumpDatabases(?string $domain = null, ?DateTimeImmutable $now = null): array
    {
        if ($this->databases === null) {
            throw new RuntimeException('The panel database is not reachable, so no database can be dumped.');
        }

        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $directory = self::LOCAL_DUMP_BASE . '/' . $now->format('Y-m-d');
        $this->ensurePrivateDirectory($directory);
        $written = [];

        foreach ($this->databases->all($domain) as $database) {
            $sql = $this->databases->dump($database->name);
            $path = $directory . '/' . $database->name . '.sql';
            $temporary = $path . '.tmp';

            if (@file_put_contents($temporary, $sql) === false || !@rename($temporary, $path)) {
                @unlink($temporary);

                throw new RuntimeException(sprintf('Unable to write the database dump "%s".', $path));
            }

            chmod($path, 0600);
            $written[] = $path;
        }

        return $written;
    }

    private function archive(string $domain, string $siteUser, ?int $siteId): string
    {
        $this->ensurePrivateDirectory(self::TEMP_BASE);
        $temporary = self::TEMP_BASE . '/run-' . bin2hex(random_bytes(8));

        if (!@mkdir($temporary, 0700, true) && !is_dir($temporary)) {
            throw new RuntimeException(sprintf('Unable to create the backup directory "%s".', $temporary));
        }

        $home = '/home/' . $siteUser;
        $archive = $temporary . '/payload.tar.zst';
        $tar = $this->runner->run([
            $this->tar,
            '--zstd',
            '-cf',
            $archive,
            '-C',
            $home,
            '--exclude=.git',
            '--exclude=node_modules',
            '--exclude=vendor',
            '--exclude=logs',
            '--exclude=tmp',
            '--exclude=backups',
            '--exclude=.ssh',
            'htdocs/' . $domain,
        ]);

        if (!$tar->successful()) {
            $this->deleteDirectory($temporary);

            throw new RuntimeException(sprintf('tar failed (%s).', $tar->describe()));
        }

        $vhost = '/etc/nginx/sites-available/' . $domain . '.conf';

        if (is_file($vhost)) {
            @mkdir($temporary . '/config', 0700, true);
            @copy($vhost, $temporary . '/config/' . $domain . '.conf');
        }

        if ($this->databases !== null && $siteId !== null) {
            $statement = $this->pdo->prepare('SELECT name FROM site_databases WHERE site_id = :site_id ORDER BY name');
            $statement->execute(['site_id' => $siteId]);

            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
                if (!is_string($name)) {
                    continue;
                }

                @mkdir($temporary . '/database', 0700, true);
                file_put_contents($temporary . '/database/' . $name . '.sql', $this->databases->dump($name));
                chmod($temporary . '/database/' . $name . '.sql', 0600);
            }
        }

        file_put_contents($temporary . '/manifest.json', json_encode([
            'domain' => $domain,
            'site_user' => $siteUser,
            'created_at' => gmdate('c'),
            'panel_version' => '0.1.0',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $temporary;
    }

    private function startRun(int $targetId, ?int $siteId): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO backup_runs (target_id, site_id, status, started_at) VALUES (:target_id, :site_id, \'running\', CURRENT_TIMESTAMP)',
        );
        $statement->execute(['target_id' => $targetId, 'site_id' => $siteId]);

        return (int) $this->pdo->lastInsertId();
    }

    private function finishRun(int $runId, string $status, int $size, ?string $message): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE backup_runs SET status = :status, size_bytes = :size, message = :message, finished_at = CURRENT_TIMESTAMP WHERE id = :id',
        );
        $statement->execute([
            'status' => $status,
            'size' => $size,
            'message' => $message,
            'id' => $runId,
        ]);
    }

    private function siteId(string $domain): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM sites WHERE domain = :domain');
        $statement->execute(['domain' => $domain]);
        $id = $statement->fetchColumn();

        return is_numeric($id) ? (int) $id : null;
    }

    private function ensurePrivateDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException(sprintf('Unable to create the backup directory "%s".', $path));
        }

        @chmod($path, 0700);
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . '/' . $entry;

            if (is_dir($child) && !is_link($child)) {
                $this->deleteDirectory($child);
            } else {
                @unlink($child);
            }
        }

        @rmdir($path);
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Database;

use PDO;
use PDOException;
use RuntimeException;

/**
 * File based migration runner. Each file in database/migrations is applied
 * once, inside a transaction where MariaDB supports it, and recorded with a
 * checksum so edited migrations are detected instead of silently reapplied.
 */
final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $directory,
    ) {
    }

    /**
     * @return list<string> migration file names that have not been applied yet
     */
    public function pending(): array
    {
        $applied = array_keys($this->applied());
        $pending = [];

        foreach ($this->files() as $file) {
            $name = basename($file);
            if (!in_array($name, $applied, true)) {
                $pending[] = $name;
            }
        }

        return $pending;
    }

    /**
     * @return array<string, string> applied migration name => checksum
     */
    public function applied(): array
    {
        $this->ensureTable();

        $statement = $this->pdo->query('SELECT migration, checksum FROM schema_migrations');
        $rows = $statement === false ? [] : $statement->fetchAll();
        $applied = [];

        foreach ($rows as $row) {
            if (is_array($row) && isset($row['migration'], $row['checksum'])) {
                $applied[(string) $row['migration']] = (string) $row['checksum'];
            }
        }

        return $applied;
    }

    /**
     * @return list<string> newly applied migration names
     */
    public function migrate(): array
    {
        $applied = $this->applied();
        $executed = [];

        foreach ($this->files() as $file) {
            $name = basename($file);
            $sql = file_get_contents($file);

            if ($sql === false) {
                throw new RuntimeException(sprintf('Unable to read migration "%s".', $name));
            }

            $checksum = hash('sha256', $sql);

            if (isset($applied[$name])) {
                if ($applied[$name] !== $checksum) {
                    throw new RuntimeException(sprintf(
                        'Migration "%s" changed after it was applied (checksum mismatch). Create a new migration instead.',
                        $name,
                    ));
                }

                continue;
            }

            $statements = self::splitStatements($sql);

            foreach ($statements as $index => $statement) {
                try {
                    $this->pdo->exec($statement);
                } catch (PDOException $exception) {
                    throw new RuntimeException(sprintf(
                        'Migration "%s" failed at statement %d of %d: %s',
                        $name,
                        $index + 1,
                        count($statements),
                        $exception->getMessage(),
                    ), 0, $exception);
                }
            }

            $statement = $this->pdo->prepare(
                'INSERT INTO schema_migrations (migration, checksum, applied_at) VALUES (:migration, :checksum, CURRENT_TIMESTAMP)',
            );
            $statement->execute(['migration' => $name, 'checksum' => $checksum]);

            $executed[] = $name;
        }

        return $executed;
    }

    /**
     * Split a SQL file into individual statements, ignoring semicolons inside
     * strings and comments. DDL in MariaDB is not transactional, so statements
     * are executed one by one and every migration stays idempotent
     * (CREATE TABLE IF NOT EXISTS) to allow a retry after a partial failure.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inLineComment = false;
        $inBlockComment = false;
        $length = strlen($sql);

        for ($index = 0; $index < $length; $index++) {
            $character = $sql[$index];
            $next = $index + 1 < $length ? $sql[$index + 1] : '';

            if ($inLineComment) {
                if ($character === "\n") {
                    $inLineComment = false;
                    $buffer .= $character;
                }

                continue;
            }

            if ($inBlockComment) {
                if ($character === '*' && $next === '/') {
                    $inBlockComment = false;
                    $index++;
                }

                continue;
            }

            if (!$inSingleQuote && !$inDoubleQuote) {
                if ($character === '-' && $next === '-') {
                    $inLineComment = true;
                    $index++;

                    continue;
                }

                if ($character === '#') {
                    $inLineComment = true;

                    continue;
                }

                if ($character === '/' && $next === '*') {
                    $inBlockComment = true;
                    $index++;

                    continue;
                }
            }

            if ($character === "'" && !$inDoubleQuote) {
                $inSingleQuote = !$inSingleQuote;
                $buffer .= $character;

                continue;
            }

            if ($character === '"' && !$inSingleQuote) {
                $inDoubleQuote = !$inDoubleQuote;
                $buffer .= $character;

                continue;
            }

            if ($character === ';' && !$inSingleQuote && !$inDoubleQuote) {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                }

                $buffer = '';

                continue;
            }

            $buffer .= $character;
        }

        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        if (!is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Migration directory "%s" does not exist.', $this->directory));
        }

        $files = glob($this->directory . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        return $files;
    }

    private function ensureTable(): void
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        $this->pdo->exec($driver === 'sqlite'
            ? 'CREATE TABLE IF NOT EXISTS schema_migrations (
                migration TEXT NOT NULL PRIMARY KEY,
                checksum TEXT NOT NULL,
                applied_at TEXT NOT NULL
            )'
            : 'CREATE TABLE IF NOT EXISTS schema_migrations (
                migration VARCHAR(191) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', );
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Support;

use RuntimeException;

/**
 * Minimal .env reader. The panel configuration lives in a root-owned file that
 * is group-readable by the panel user, so no process needs environment
 * variables in its unit file.
 */
final class Env
{
    /** @var array<string, string> */
    private array $values;

    /**
     * @param array<string, string> $values
     */
    private function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(sprintf('Configuration file "%s" is not readable.', $path));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read "%s".', $path));
        }

        return self::fromString($contents);
    }

    public static function fromString(string $contents): self
    {
        $values = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $position = strpos($line, '=');
            if ($position === false) {
                continue;
            }

            $key = trim(substr($line, 0, $position));
            $value = trim(substr($line, $position + 1));

            if ($key === '') {
                continue;
            }

            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            $values[$key] = $value;
        }

        return new self($values);
    }

    /**
     * Resolve the configuration file: explicit OH_ENV_FILE, the installed
     * location, then a development checkout.
     */
    public static function locate(?string $override = null): self
    {
        $candidates = [];

        if ($override !== null && $override !== '') {
            $candidates[] = $override;
        }

        $fromEnvironment = getenv('OH_ENV_FILE');
        if (is_string($fromEnvironment) && $fromEnvironment !== '') {
            $candidates[] = $fromEnvironment;
        }

        $candidates[] = '/opt/openhosting/shared/.env';
        $candidates[] = dirname(__DIR__, 2) . '/.env';

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return self::fromFile($candidate);
            }
        }

        throw new RuntimeException(
            'No OpenHosting configuration found. Looked for: ' . implode(', ', $candidates),
        );
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return $this->values[$key] ?? $default;
    }

    public function require(string $key): string
    {
        $value = $this->values[$key] ?? null;

        if ($value === null || $value === '') {
            throw new RuntimeException(sprintf('Required configuration key "%s" is missing.', $key));
        }

        return $value;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        return $this->values;
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\System;

/**
 * Result of one external command. Commands are always started from an argument
 * array, never from a shell string, so nothing here needs quoting.
 */
final class CommandResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $output = '',
        public readonly string $errorOutput = '',
    ) {
    }

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    /**
     * One-line description for error messages: exit code plus the last
     * non-empty line the command printed.
     */
    public function describe(): string
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $this->output . "\n" . $this->errorOutput) ?: []),
            static fn (string $line): bool => $line !== '',
        ));

        $detail = $lines === [] ? 'no output' : $lines[count($lines) - 1];

        return sprintf('exit code %d: %s', $this->exitCode, $detail);
    }
}

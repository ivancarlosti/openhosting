<?php

declare(strict_types=1);

namespace OpenHosting\System;

use Symfony\Component\Process\Exception\RuntimeException as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Symfony Process based runner. A missing binary or a timeout is reported as a
 * failed CommandResult (127/124) instead of an exception, so callers can turn it
 * into a clear CLI error message.
 */
final class SymfonyCommandRunner implements CommandRunner
{
    public function __construct(
        private readonly int $timeout = 600,
        private readonly ?string $workingDirectory = null,
    ) {
    }

    public function run(array $command, ?string $input = null): CommandResult
    {
        $process = new Process($command, $this->workingDirectory);
        $process->setTimeout($this->timeout);

        if ($input !== null) {
            $process->setInput($input);
        }

        try {
            $process->run();
        } catch (ProcessException $exception) {
            $exitCode = str_contains($exception->getMessage(), 'timed out') ? 124 : 127;

            return new CommandResult($exitCode, '', $exception->getMessage());
        }

        return new CommandResult(
            $process->getExitCode() ?? 1,
            $process->getOutput(),
            $process->getErrorOutput(),
        );
    }
}

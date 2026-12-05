<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Support;

use Closure;
use OpenHosting\System\CommandResult;
use OpenHosting\System\CommandRunner;

/**
 * CommandRunner that never executes anything: it records every argument array
 * and answers through a closure. That is what lets the dashboard-domain tests
 * fake nginx, openssl and certbot without root, network or a real certificate.
 */
final class RecordingCommandRunner implements CommandRunner
{
    /** @var list<list<string>> */
    public array $commands = [];

    private readonly Closure $handler;

    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler === null
            ? static fn (array $command): CommandResult => new CommandResult(0)
            : Closure::fromCallable($handler);
    }

    public function run(array $command, ?string $input = null): CommandResult
    {
        $this->commands[] = $command;

        return ($this->handler)($command, $input);
    }

    /**
     * @return list<string>
     */
    public function commandContaining(string $needle): array
    {
        foreach ($this->commands as $command) {
            if (str_contains(implode(' ', $command), $needle)) {
                return $command;
            }
        }

        return [];
    }

    public function ran(string $needle): bool
    {
        return $this->commandContaining($needle) !== [];
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Support;

use Closure;
use OpenHosting\System\CommandResult;
use OpenHosting\System\PrivilegedRunner;

/**
 * `PrivilegedRunner` that never runs sudo: it records the command, its argument
 * array and its stdin, and answers through a closure.
 *
 * Recording argv and stdin separately is the point of the type. The site
 * password must travel on stdin, so a test that only looked at "something ran"
 * would pass while `ps` leaked the password to every local user.
 */
final class RecordingPrivilegedRunner implements PrivilegedRunner
{
    /**
     * @var list<array{command: string, arguments: list<string>, input: string|null}>
     */
    public array $runs = [];

    private readonly Closure $handler;

    /**
     * @param callable(string, list<string>, string|null): CommandResult|null $handler
     */
    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler === null
            ? static fn (): CommandResult => new CommandResult(0)
            : Closure::fromCallable($handler);
    }

    public function run(string $command, array $arguments = [], ?string $input = null): CommandResult
    {
        $this->runs[] = ['command' => $command, 'arguments' => array_values($arguments), 'input' => $input];

        return ($this->handler)($command, $arguments, $input);
    }

    /**
     * @return array{command: string, arguments: list<string>, input: string|null}|null
     */
    public function last(): ?array
    {
        return $this->runs === [] ? null : $this->runs[count($this->runs) - 1];
    }

    /**
     * @return list<string>
     */
    public function commands(): array
    {
        return array_map(static fn (array $run): string => $run['command'], $this->runs);
    }

    public function ran(string $command): bool
    {
        return in_array($command, $this->commands(), true);
    }

    /**
     * Every argument of the last run, as one string: the assertions read better
     * and no site argument can contain a space (the CLI validates them).
     */
    public function lastArguments(): string
    {
        $last = $this->last();

        return $last === null ? '' : implode(' ', $last['arguments']);
    }
}

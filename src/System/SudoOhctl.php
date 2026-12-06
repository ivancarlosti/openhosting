<?php

declare(strict_types=1);

namespace OpenHosting\System;

use InvalidArgumentException;

/**
 * `sudo -n -- /usr/local/bin/ohctl <command> <arguments>`.
 *
 * `-n` (non-interactive) is the important flag: without it a broken sudoers
 * entry makes the panel wait for a password on a stdin nobody can type into,
 * and the request only fails when the FPM timeout kills it. With `-n` sudo
 * answers "sudo: a password is required" at once, which the caller can turn
 * into a clear message for the operator.
 *
 * The command name is checked against the `area:verb` shape of the CLI, so a
 * controller can never smuggle an option or a path into the command slot, and
 * the timeout stays below the panel pool's `fastcgi_read_timeout`.
 */
final class SudoOhctl implements PrivilegedRunner
{
    /** Where the installer puts the wrapper (`bin/ohctl` is not readable by the panel user). */
    public const DEFAULT_BINARY = '/usr/local/bin/ohctl';

    /** Seconds a privileged command may run inside a panel request. */
    public const DEFAULT_TIMEOUT = 240;

    /** Exit code Symfony Process reports for a command it had to kill. */
    public const TIMEOUT_EXIT_CODE = 124;

    /**
     * @param CommandRunner $runner SymfonyProcess runner; injected in tests
     * @param string        $sudo   absolute path of sudo
     * @param string        $ohctl  absolute path of the installed wrapper
     */
    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(self::DEFAULT_TIMEOUT),
        private readonly string $sudo = '/usr/bin/sudo',
        private readonly string $ohctl = self::DEFAULT_BINARY,
    ) {
    }

    public function run(string $command, array $arguments = [], ?string $input = null): CommandResult
    {
        if (preg_match('/^[a-z0-9]+(?::[a-z0-9-]+)+$/', $command) !== 1) {
            throw new InvalidArgumentException(sprintf('Refusing to run the unknown ohctl command "%s".', $command));
        }

        foreach ($arguments as $argument) {
            if (!is_string($argument) || str_contains($argument, "\0")) {
                throw new InvalidArgumentException('Every ohctl argument must be a string without a NUL byte.');
            }
        }

        return $this->runner->run([$this->sudo, '-n', '--', $this->ohctl, $command, ...$arguments], $input);
    }
}

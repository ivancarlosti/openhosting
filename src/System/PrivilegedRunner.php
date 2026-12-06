<?php

declare(strict_types=1);

namespace OpenHosting\System;

/**
 * Runs one privileged OpenHosting command (`ohctl`) on behalf of the panel.
 *
 * The panel runs as the unprivileged `openhosting` account and may only reach
 * root through the sudoers entry the installer writes for `bin/ohctl`. This
 * interface is the single seam between a controller and that entry, so every
 * test can prove what argv a form produced without sudo, nginx or php-fpm.
 *
 * Implementations must never build a shell string: an argument array is the
 * only thing that survives a domain, a path or a password unharmed.
 */
interface PrivilegedRunner
{
    /**
     * @param list<string> $arguments full `--name=value` arguments, already validated
     * @param string|null  $input     data for the command's stdin; never on argv
     */
    public function run(string $command, array $arguments = [], ?string $input = null): CommandResult;
}

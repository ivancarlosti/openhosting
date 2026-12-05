<?php

declare(strict_types=1);

namespace OpenHosting\System;

/**
 * The single seam through which OpenHosting executes external programs.
 *
 * Implementations receive an argument array and must never concatenate it into
 * a shell command, so a validated domain can never turn into shell syntax.
 */
interface CommandRunner
{
    /**
     * @param list<string> $command executable plus arguments
     */
    public function run(array $command, ?string $input = null): CommandResult;
}

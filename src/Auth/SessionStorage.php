<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

/**
 * The little bit of PHP's session machinery `Session` relies on.
 *
 * Splitting it out is what makes the idle/absolute timeout and the id rotation
 * testable: `tests/Support/ArraySessionStorage` keeps the array in memory
 * instead of touching cookies.
 */
interface SessionStorage
{
    public function start(): void;

    public function id(): string;

    /**
     * @return array<string, mixed>
     */
    public function read(): array;

    /**
     * @param array<string, mixed> $data
     */
    public function write(array $data): void;

    public function regenerate(): void;

    public function destroy(): void;
}

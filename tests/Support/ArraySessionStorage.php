<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Support;

use OpenHosting\Auth\SessionStorage;

/**
 * A SessionStorage that keeps its data in memory, so session timeouts, id
 * rotation and CSRF behaviour can be tested without cookies or PHP's session
 * module.
 */
final class ArraySessionStorage implements SessionStorage
{
    /**
     * @var array<string, mixed>
     */
    private array $data = [];

    private string $id = 'session-1';

    private int $regenerations = 0;

    private bool $started = false;

    private bool $destroyed = false;

    public function start(): void
    {
        $this->started = true;
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        return $this->data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function write(array $data): void
    {
        $this->data = $data;
    }

    public function regenerate(): void
    {
        $this->regenerations++;
        $this->id = 'session-' . ($this->regenerations + 1);
    }

    public function destroy(): void
    {
        $this->data = [];
        $this->destroyed = true;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function seed(array $data): void
    {
        $this->data = $data;
    }

    public function regenerations(): int
    {
        return $this->regenerations;
    }

    public function isDestroyed(): bool
    {
        return $this->destroyed;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }
}

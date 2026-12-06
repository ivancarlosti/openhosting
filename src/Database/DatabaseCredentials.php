<?php

declare(strict_types=1);

namespace OpenHosting\Database;

/**
 * The credentials returned once when a database is created. The password is
 * never stored in plaintext; this object is the only time it leaves the CLI.
 */
final class DatabaseCredentials
{
    /**
     * @param list<string> $hosts
     */
    public function __construct(
        public readonly string $name,
        public readonly string $username,
        public readonly string $password,
        public readonly array $hosts = ['localhost', '127.0.0.1'],
    ) {
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Site;

use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use RuntimeException;

/**
 * Allocates the loopback port of a site pool.
 *
 * nginx proxies to `127.0.0.1:<port>`, so two sites must never share one. The
 * database knows the ports of sites `ohctl` created; a pool created by hand is
 * invisible there, which is why the listening sockets are consulted as well.
 */
final class PortAllocator
{
    public const FIRST_PORT = 9100;
    public const LAST_PORT = 9199;

    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly string $ss = '/usr/bin/ss',
        private readonly int $first = self::FIRST_PORT,
        private readonly int $last = self::LAST_PORT,
    ) {
    }

    /**
     * @param list<int> $reserved ports already recorded in `sites.php_fpm_port`
     */
    public function allocate(array $reserved = []): int
    {
        $listening = $this->listeningPorts();

        for ($port = $this->first; $port <= $this->last; $port++) {
            if (in_array($port, $reserved, true) || isset($listening[$port])) {
                continue;
            }

            return $port;
        }

        throw new RuntimeException(sprintf(
            'No free PHP-FPM port between %d and %d; pass --php-fpm-port explicitly after checking "ss -ltn".',
            $this->first,
            $this->last,
        ));
    }

    /**
     * @param list<int> $reserved
     */
    public function isAvailable(int $port, array $reserved = []): bool
    {
        if ($port < 1024 || $port > 65535) {
            return false;
        }

        return !in_array($port, $reserved, true) && !isset($this->listeningPorts()[$port]);
    }

    /**
     * @return array<int, true>
     */
    public function listeningPorts(): array
    {
        $result = $this->runner->run([$this->ss, '-ltnH']);

        if (!$result->successful()) {
            return [];
        }

        $ports = [];

        foreach (preg_split('/\R/', $result->output) ?: [] as $line) {
            // "LISTEN 0 511 127.0.0.1:9101 0.0.0.0:*"
            $columns = preg_split('/\s+/', trim($line)) ?: [];
            $local = $columns[3] ?? '';
            $separator = strrpos($local, ':');

            if ($separator === false) {
                continue;
            }

            $port = substr($local, $separator + 1);

            if (ctype_digit($port)) {
                $ports[(int) $port] = true;
            }
        }

        return $ports;
    }
}

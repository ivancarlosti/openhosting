<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConnectionTest extends TestCase
{
    #[DataProvider('supportedEngines')]
    public function testAcceptsMariaDb12(string $engine): void
    {
        Connection::assertEngine($engine);
        self::assertStringStartsWith('12.', Connection::series($engine));

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function supportedEngines(): iterable
    {
        yield 'mariadb 12.3' => ['MARIADB_12.3'];
        yield 'mariadb 12.11' => ['MARIADB_12.11'];
    }

    #[DataProvider('unsupportedEngines')]
    public function testRejectsEverythingElse(string $engine): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MariaDB 12.x');

        Connection::assertEngine($engine);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedEngines(): iterable
    {
        yield 'mysql 8' => ['MYSQL_8.0'];
        yield 'mariadb 11' => ['MARIADB_11.4'];
        yield 'mariadb 10' => ['MARIADB_10.11'];
        yield 'lowercase' => ['mariadb_12.3'];
        yield 'empty' => [''];
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Support\Env;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EnvTest extends TestCase
{
    public function testParsesKeyValuePairsAndIgnoresNoise(): void
    {
        $env = Env::fromString(<<<'ENVFILE'
# OpenHosting configuration
APP_NAME=OpenHosting

DB_ENGINE=MARIADB_12.3
DB_PASSWORD="s3cr3t"
VALKEY_HOST='127.0.0.1'
BROKEN_LINE
ENVFILE);

        self::assertSame('OpenHosting', $env->get('APP_NAME'));
        self::assertSame('MARIADB_12.3', $env->get('DB_ENGINE'));
        self::assertSame('s3cr3t', $env->get('DB_PASSWORD'));
        self::assertSame('127.0.0.1', $env->get('VALKEY_HOST'));
        self::assertNull($env->get('MISSING'));
        self::assertSame('fallback', $env->get('MISSING', 'fallback'));
    }

    public function testRequireThrowsForMissingOrEmptyValues(): void
    {
        $env = Env::fromString("EMPTY=\n");

        $this->expectException(RuntimeException::class);
        $env->require('EMPTY');
    }

    public function testRequireReturnsValues(): void
    {
        $env = Env::fromString("DB_DATABASE=openhosting\n");

        self::assertSame('openhosting', $env->require('DB_DATABASE'));
    }

    public function testFromFileThrowsWhenTheFileIsMissing(): void
    {
        $this->expectException(RuntimeException::class);

        Env::fromFile('/nonexistent/openhosting/.env');
    }

    public function testAllExposesEveryValue(): void
    {
        $env = Env::fromString("A=1\nB=2\n");

        self::assertSame(['A' => '1', 'B' => '2'], $env->all());
    }
}

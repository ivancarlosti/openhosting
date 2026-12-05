<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    public function testSplitsStatementsOnSemicolons(): void
    {
        $statements = Migrator::splitStatements(<<<'SQL'
CREATE TABLE a (id INT);
CREATE TABLE b (id INT);
INSERT INTO a VALUES (1);
SQL);

        self::assertCount(3, $statements);
        self::assertSame('CREATE TABLE a (id INT)', $statements[0]);
        self::assertSame('INSERT INTO a VALUES (1)', $statements[2]);
    }

    public function testIgnoresLineCommentsAndBlockComments(): void
    {
        $statements = Migrator::splitStatements(<<<'SQL'
-- OpenHosting migration
# hash comment
CREATE TABLE a (
    id INT
);
/* a block comment; with a semicolon */
CREATE TABLE b (id INT);
SQL);

        self::assertCount(2, $statements);
        self::assertStringStartsWith('CREATE TABLE a', $statements[0]);
        self::assertSame('CREATE TABLE b (id INT)', $statements[1]);
    }

    public function testKeepsSemicolonsInsideStrings(): void
    {
        $statements = Migrator::splitStatements(<<<'SQL'
INSERT INTO settings (name, value) VALUES ('panel.motto', 'one; two; three');
UPDATE settings SET value = "a;b" WHERE name = 'panel.motto';
SQL);

        self::assertCount(2, $statements);
        self::assertStringContainsString("'one; two; three'", $statements[0]);
        self::assertStringContainsString('"a;b"', $statements[1]);
    }

    public function testTrailingSemicolonDoesNotCreateEmptyStatements(): void
    {
        self::assertSame([], Migrator::splitStatements('   -- nothing here' . "\n"));
        self::assertCount(1, Migrator::splitStatements('SELECT 1;'));
    }
}

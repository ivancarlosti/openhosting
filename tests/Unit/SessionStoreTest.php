<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Auth\SessionStore;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Session persistence, exercised on SQLite because the handler deliberately
 * avoids MySQL-only upserts: one UPDATE-then-INSERT path has to work on both
 * engines.
 */
final class SessionStoreTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }

        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE sessions (
    id TEXT NOT NULL PRIMARY KEY,
    user_id INTEGER NULL,
    ip_address TEXT NULL,
    user_agent TEXT NULL,
    payload TEXT NOT NULL,
    last_activity INTEGER NOT NULL
)
SQL);
    }

    public function testWriteInsertsAndReadReturnsThePayload(): void
    {
        $store = new SessionStore($this->pdo, '203.0.113.9', 'curl/8', 1000);

        self::assertTrue($store->write('session-1', 'payload-a'));
        self::assertSame('payload-a', $store->read('session-1'));
        self::assertSame('', $store->read('unknown'));
    }

    public function testWriteUpdatesAnExistingRowWithoutADuplicateKey(): void
    {
        $store = new SessionStore($this->pdo, null, null, 1000);

        $store->write('session-1', 'first');
        $store->write('session-1', 'second');

        self::assertSame('second', $store->read('session-1'));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
    }

    public function testBindUserAttributesTheRow(): void
    {
        $store = new SessionStore($this->pdo, '203.0.113.9', 'curl/8', 1000);
        $store->bindUser(7);

        $store->write('session-1', 'payload');

        $row = $this->pdo->query('SELECT user_id, ip_address, user_agent, last_activity FROM sessions')->fetch();
        self::assertIsArray($row);
        self::assertSame(7, (int) $row['user_id']);
        self::assertSame('203.0.113.9', $row['ip_address']);
        self::assertSame('curl/8', $row['user_agent']);
        self::assertSame(1000, (int) $row['last_activity']);
    }

    public function testDestroyRemovesTheRow(): void
    {
        $store = new SessionStore($this->pdo);
        $store->write('session-1', 'payload');

        self::assertTrue($store->destroy('session-1'));
        self::assertFalse($store->validateId('session-1'));
        self::assertSame('', $store->read('session-1'));
    }

    public function testValidateIdOnlyAcceptsKnownSessions(): void
    {
        $store = new SessionStore($this->pdo);
        $store->write('session-1', 'payload');

        self::assertTrue($store->validateId('session-1'));
        self::assertFalse($store->validateId('session-2'));
    }

    public function testUpdateTimestampIsWhatStrictModeCallsForAKnownId(): void
    {
        $store = new SessionStore($this->pdo, null, null, 1000);
        $store->write('session-1', 'payload');

        $later = new SessionStore($this->pdo, null, null, 2000);
        self::assertTrue($later->updateTimestamp('session-1', 'payload'));

        self::assertSame(2000, (int) $this->pdo->query('SELECT last_activity FROM sessions')->fetchColumn());
    }

    public function testGarbageCollectionDropsOnlyStaleRows(): void
    {
        $store = new SessionStore($this->pdo, null, null, 10_000);
        $store->write('stale', 'payload');
        $this->pdo->exec("UPDATE sessions SET last_activity = 100 WHERE id = 'stale'");
        $store->write('fresh', 'payload');

        self::assertSame(1, $store->gc(3600));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        self::assertTrue($store->validateId('fresh'));
    }

    public function testOpenAndCloseAreNoOps(): void
    {
        $store = new SessionStore($this->pdo);

        self::assertTrue($store->open('/var/lib/php/sessions', 'OHPANELID'));
        self::assertTrue($store->close());
    }
}

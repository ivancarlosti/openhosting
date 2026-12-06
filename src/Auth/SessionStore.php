<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use PDO;
use PDOException;
use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * DB-backed sessions in the panel `sessions` table.
 *
 * `user_id`, `ip_address` and `user_agent` are captured so an administrator can
 * later see and revoke "who is signed in from where"; the panel itself only
 * reads `payload` back.
 *
 * Only portable SQL is used (`UPDATE` then `INSERT` when the row is missing)
 * because the same class is exercised by the SQLite unit tests.
 */
final class SessionStore implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private ?int $userId = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $ipAddress = null,
        private readonly ?string $userAgent = null,
        private readonly ?int $now = null,
    ) {
    }

    /**
     * Called by the front controller right after `Session::login()`, so the row
     * that PHP writes at the end of the request is already attributed.
     */
    public function bindUser(?int $userId): void
    {
        $this->userId = $userId;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        $statement = $this->pdo->prepare('SELECT payload FROM sessions WHERE id = :id');
        $statement->execute(['id' => $id]);
        $payload = $statement->fetchColumn();

        return is_string($payload) ? $payload : '';
    }

    public function write(string $id, string $data): bool
    {
        $values = [
            'id' => $id,
            'payload' => $data,
            'last_activity' => $this->timestamp(),
        ];

        // An UPDATE that changes nothing reports 0 affected rows, so existence
        // has to be checked explicitly - otherwise a second write within the
        // same second would fall through to a duplicate-key INSERT.
        if ($this->validateId($id)) {
            $this->update($id, $data);

            return true;
        }

        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO sessions (id, user_id, ip_address, user_agent, payload, last_activity)'
                . ' VALUES (:id, :user_id, :ip_address, :user_agent, :payload, :last_activity)',
            );
            $insert->execute($values + [
                'user_id' => $this->userId,
                'ip_address' => $this->ipAddress,
                'user_agent' => $this->userAgent,
            ]);
        } catch (PDOException) {
            // A concurrent request inserted the same id first.
            $this->update($id, $data);
        }

        return true;
    }

    public function destroy(string $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE id = :id');
        $statement->execute(['id' => $id]);

        return true;
    }

    public function gc(int $max_lifetime): int
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE last_activity < :threshold');
        $statement->execute(['threshold' => $this->timestamp() - $max_lifetime]);

        return $statement->rowCount();
    }

    /**
     * Strict mode: an id the database does not know is refused instead of being
     * adopted, which is what stops session fixation.
     */
    public function validateId(string $id): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM sessions WHERE id = :id');
        $statement->execute(['id' => $id]);

        return $statement->fetchColumn() !== false;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE sessions SET last_activity = :last_activity WHERE id = :id',
        );
        $statement->execute(['last_activity' => $this->timestamp(), 'id' => $id]);

        return true;
    }

    private function timestamp(): int
    {
        return $this->now ?? time();
    }

    private function update(string $id, string $data): void
    {
        $bind = $this->userId === null;
        $statement = $this->pdo->prepare(
            'UPDATE sessions SET payload = :payload, last_activity = :last_activity'
            . ($bind ? '' : ', user_id = :user_id')
            . ' WHERE id = :id',
        );
        $parameters = [
            'payload' => $data,
            'last_activity' => $this->timestamp(),
            'id' => $id,
        ];

        if (!$bind) {
            $parameters['user_id'] = $this->userId;
        }

        $statement->execute($parameters);
    }
}

<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use PDO;
use Throwable;

/**
 * Audit trail in the panel `events` table: sign-ins, lockouts, first-account
 * creation and failed CSRF checks land here, next to the CLI events
 * (`SiteRepository::recordEvent`, `PanelConfig::recordEvent`).
 *
 * Auditing never breaks the request it describes, so a failing INSERT is
 * swallowed - the login itself already succeeded or failed on its own merits.
 */
final class EventLog
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, string|int|bool|null> $context
     */
    public function record(
        string $type,
        string $message,
        array $context = [],
        ?int $userId = null,
        ?string $ipAddress = null,
        string $severity = 'info',
    ): void {
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO events (user_id, type, severity, message, context, ip_address)'
                . ' VALUES (:user_id, :type, :severity, :message, :context, :ip_address)',
            );
            $statement->execute([
                'user_id' => $userId,
                'type' => $type,
                'severity' => $severity,
                'message' => mb_substr($message, 0, 500),
                'context' => $context === []
                    ? null
                    : json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'ip_address' => $ipAddress,
            ]);
        } catch (Throwable) {
            // Auditing is best effort; see the class docblock.
        }
    }

    public function loginSucceeded(int $userId, string $username, ?string $ipAddress): void
    {
        $this->record('auth.login', sprintf('User "%s" signed in.', $username), ['username' => $username], $userId, $ipAddress);
    }

    public function loginFailed(string $login, ?string $ipAddress, bool $locked): void
    {
        $this->record(
            $locked ? 'auth.locked' : 'auth.failed',
            $locked
                ? sprintf('Too many failed sign-in attempts for "%s"; the account is locked.', $login)
                : sprintf('Failed sign-in attempt for "%s".', $login),
            ['login' => $login],
            null,
            $ipAddress,
            $locked ? 'warning' : 'info',
        );
    }
}

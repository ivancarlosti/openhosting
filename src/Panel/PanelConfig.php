<?php

declare(strict_types=1);

namespace OpenHosting\Panel;

use OpenHosting\Database\Connection;
use OpenHosting\Support\Env;
use PDO;
use Throwable;

/**
 * The dashboard domain and its certificate metadata, stored in the generic
 * `settings` table so the panel UI reads exactly what the CLI wrote.
 *
 * Settings, not a dedicated table: there is a single panel certificate, and
 * `certificates` is site-scoped (NOT NULL site_id).
 */
final class PanelConfig
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Best-effort open: a panel database that is not reachable must not stop an
     * administrator from pointing nginx at a domain, so null is returned and the
     * command warns instead.
     */
    public static function open(?string $envFile = null): ?self
    {
        try {
            return new self(Connection::panel(Env::locate($envFile)));
        } catch (Throwable) {
            return null;
        }
    }

    public function domain(): ?string
    {
        $domain = $this->get('panel.domain');

        return $domain === null || $domain === '' ? null : $domain;
    }

    public function get(string $name): ?string
    {
        $statement = $this->pdo->prepare('SELECT value FROM settings WHERE name = :name');
        $statement->execute(['name' => $name]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    public function set(string $name, ?string $value): void
    {
        // Portable update-then-insert: SQLite has no ON DUPLICATE KEY UPDATE.
        $update = $this->pdo->prepare('UPDATE settings SET value = :value WHERE name = :name');
        $update->execute(['name' => $name, 'value' => $value]);

        if ($update->rowCount() > 0) {
            return;
        }

        $exists = $this->pdo->prepare('SELECT 1 FROM settings WHERE name = :name');
        $exists->execute(['name' => $name]);

        if ($exists->fetchColumn() !== false) {
            return;
        }

        $insert = $this->pdo->prepare('INSERT INTO settings (name, value) VALUES (:name, :value)');
        $insert->execute(['name' => $name, 'value' => $value]);
    }

    public function setDomain(string $domain, ?string $email, PanelDomainStatus $status): void
    {
        $this->set('panel.domain', $domain);

        if ($email !== null && $email !== '') {
            $this->set('acme.email', $email);
        }

        $this->set('panel.certificate.type', $status->certificateType ?? 'self-signed');
        $this->set('panel.certificate.issuer', $status->issuer ?? '');
        $this->set('panel.certificate.not_after', $status->notAfter ?? '');
        $this->set('panel.certificate.updated_at', date('Y-m-d H:i:s'));
    }

    public function clearDomain(): void
    {
        $this->set('panel.domain', '');
        $this->set('panel.certificate.updated_at', date('Y-m-d H:i:s'));
    }

    /**
     * @param array<string, string|int|bool|null> $context
     */
    public function recordEvent(string $type, string $message, array $context = []): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO events (type, severity, message, context) VALUES (:type, :severity, :message, :context)',
        );
        $statement->execute([
            'type' => $type,
            'severity' => 'info',
            'message' => $message,
            'context' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }
}

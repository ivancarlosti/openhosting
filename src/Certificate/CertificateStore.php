<?php

declare(strict_types=1);

namespace OpenHosting\Certificate;

use OpenHosting\Support\DomainValidator;
use OpenHosting\System\CommandRunner;
use OpenHosting\System\SymfonyCommandRunner;
use RuntimeException;

/**
 * Filesystem owner of the TLS material nginx reads:
 *   /etc/openhosting/ssl/sites/<domain>.crt   0644
 *   /etc/openhosting/ssl/sites/<domain>.key   0600
 *
 * The Let's Encrypt lineage in /etc/letsencrypt is never used directly: certbot
 * renews there and a deploy hook copies the result here, so nginx always reads a
 * file this class controls.
 */
final class CertificateStore
{
    public function __construct(
        private readonly CommandRunner $runner = new SymfonyCommandRunner(),
        private readonly string $directory = '/etc/openhosting/ssl/sites',
        private readonly string $acmeWebroot = '/var/lib/openhosting/acme',
        private readonly string $openssl = '/usr/bin/openssl',
    ) {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Webroot for certbot's HTTP-01 validation; the dashboard vhost serves
     * "/.well-known/acme-challenge/" out of it over plain HTTP.
     */
    public function acmeWebroot(): string
    {
        return $this->acmeWebroot;
    }

    public function challengeDirectory(): string
    {
        return $this->acmeWebroot . '/.well-known/acme-challenge';
    }

    public function certificatePath(string $domain): string
    {
        return sprintf('%s/%s.crt', $this->directory, DomainValidator::assertDomain($domain));
    }

    public function keyPath(string $domain): string
    {
        return sprintf('%s/%s.key', $this->directory, DomainValidator::assertDomain($domain));
    }

    public function has(string $domain): bool
    {
        return is_file($this->certificatePath($domain)) && is_file($this->keyPath($domain));
    }

    public function ensureDirectories(): void
    {
        foreach ([[$this->directory, 0700], [$this->challengeDirectory(), 0755]] as [$path, $mode]) {
            if (!is_dir($path) && !@mkdir($path, $mode, true) && !is_dir($path)) {
                throw new RuntimeException(sprintf('Unable to create directory "%s".', $path));
            }

            // Repair the mode on an existing directory too: a hand-created
            // webroot with 0777 would otherwise stay world-writable forever.
            @chmod($path, $mode);
        }
    }

    /**
     * Short-lived placeholder so nginx can load the vhost before a trusted
     * certificate exists. It is replaced by install() once ACME succeeded.
     */
    public function createSelfSigned(string $domain, int $days = 1): void
    {
        $domain = DomainValidator::assertDomain($domain);
        $this->ensureDirectories();

        $certificate = $this->certificatePath($domain);
        $key = $this->keyPath($domain);

        $result = $this->runner->run([
            $this->openssl, 'req', '-x509', '-nodes', '-newkey', 'rsa:2048',
            '-sha256', '-days', (string) $days,
            '-subj', sprintf('/CN=%s/O=OpenHosting placeholder', $domain),
            // Modern clients ignore CN and require a subjectAltName; without
            // it even "accept the warning" flows behave inconsistently.
            '-addext', 'subjectAltName=DNS:' . $domain,
            '-keyout', $key,
            '-out', $certificate,
        ]);

        if (!$result->successful() || !is_file($certificate) || !is_file($key)) {
            throw new RuntimeException(sprintf(
                'Unable to generate a self-signed certificate for "%s" (%s).',
                $domain,
                $result->describe(),
            ));
        }

        chmod($key, 0600);
        chmod($certificate, 0644);
    }

    /**
     * Atomically install a certificate and its key.
     */
    public function install(string $domain, string $certificate, string $key): void
    {
        $domain = DomainValidator::assertDomain($domain);
        $this->ensureDirectories();

        $this->write($this->certificatePath($domain), $certificate, 0644);
        $this->write($this->keyPath($domain), $key, 0600);
    }

    /**
     * @return array{issuer: string, subject: string, not_after: string|null, trusted: bool}|null
     */
    public function inspect(string $domain): ?array
    {
        $path = $this->certificatePath($domain);

        if (!is_file($path)) {
            return null;
        }

        $result = $this->runner->run([$this->openssl, 'x509', '-in', $path, '-noout', '-issuer', '-subject', '-enddate']);

        if (!$result->successful()) {
            return null;
        }

        $issuer = $this->value($result->output, 'issuer');
        $subject = $this->value($result->output, 'subject');
        $notAfter = $this->value($result->output, 'notAfter');
        $timestamp = $notAfter === '' ? false : strtotime($notAfter);

        return [
            'issuer' => $issuer,
            'subject' => $subject,
            'not_after' => $timestamp === false ? null : date('Y-m-d', $timestamp),
            // A self-signed certificate is its own issuer; anything else came
            // from a CA and may therefore be advertised over HTTP/3.
            'trusted' => $issuer !== '' && $subject !== '' && $issuer !== $subject,
        ];
    }

    public function isTrusted(string $domain): bool
    {
        $details = $this->inspect($domain);

        return $details['trusted'] ?? false;
    }

    private function write(string $path, string $contents, int $mode): void
    {
        $temporary = $path . '.tmp';

        if (@file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write "%s".', $temporary));
        }

        chmod($temporary, $mode);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Unable to move "%s" into place.', $temporary));
        }
    }

    private function value(string $output, string $field): string
    {
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (str_starts_with($line, $field . '=')) {
                return trim(substr($line, strlen($field) + 1));
            }
        }

        return '';
    }
}

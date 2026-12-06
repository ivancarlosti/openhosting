<?php

declare(strict_types=1);

namespace OpenHosting\Database;

use OpenHosting\Support\Env;
use RuntimeException;

/**
 * Encrypts database passwords before they are written to the panel database.
 *
 * The panel needs the plaintext to show an operator the credentials once and to
 * build a dump command, but `database_users` must not become a plaintext
 * password file. AES-256-GCM with a key derived from `APP_KEY` gives
 * authenticated encryption; a corrupted or tampered value fails to decrypt
 * instead of returning garbage.
 */
final class CredentialCipher
{
    private const PREFIX = 'v1:';
    private const CIPHER = 'aes-256-gcm';
    private const NONCE_LENGTH = 12;
    private const TAG_LENGTH = 16;

    private readonly string $key;

    public function __construct(string $appKey)
    {
        if (strlen($appKey) < 16) {
            throw new RuntimeException('APP_KEY is too short to encrypt database credentials; it must be at least 16 characters.');
        }

        $this->key = hash('sha256', $appKey, true);
    }

    public static function fromEnv(Env $env): self
    {
        return new self($env->require('APP_KEY'));
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag);

        if ($ciphertext === false) {
            throw new RuntimeException('Unable to encrypt the database password.');
        }

        return self::PREFIX . base64_encode($nonce . $tag . $ciphertext);
    }

    public function decrypt(string $payload): string
    {
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new RuntimeException('The stored database password has an unknown format.');
        }

        $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);

        if ($raw === false || strlen($raw) <= self::NONCE_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('The stored database password is corrupted.');
        }

        $nonce = substr($raw, 0, self::NONCE_LENGTH);
        $tag = substr($raw, self::NONCE_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($raw, self::NONCE_LENGTH + self::TAG_LENGTH);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag);

        if ($plaintext === false) {
            throw new RuntimeException('Unable to decrypt the stored database password; APP_KEY may have changed.');
        }

        return $plaintext;
    }
}

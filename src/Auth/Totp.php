<?php

declare(strict_types=1);

namespace OpenHosting\Auth;

use InvalidArgumentException;

/**
 * RFC 6238 TOTP with the SHA-1 profile every authenticator app supports.
 *
 * The secret is stored base32 (the format `otpauth://` and every phone expect),
 * codes are six digits and live for 30 seconds. Verification accepts one step
 * before and after the current one so a phone whose clock is a few seconds off
 * still signs in, without accepting codes indefinitely.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const PERIOD = 30;

    public const DIGITS = 6;

    public const WINDOW = 1;

    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes(max(1, $bytes)));
    }

    public static function base32Encode(string $binary): string
    {
        $bits = '';
        $length = strlen($binary);

        for ($index = 0; $index < $length; $index++) {
            $bits .= str_pad(decbin(ord($binary[$index])), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';

        foreach (str_split($bits, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $encoded .= self::ALPHABET[(int) bindec($chunk)];
        }

        return $encoded;
    }

    public static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(preg_replace('/[^A-Z2-7]/', '', $encoded) ?? '');

        if ($encoded === '') {
            return '';
        }

        $bits = '';

        foreach (str_split($encoded) as $character) {
            $position = strpos(self::ALPHABET, $character);

            if ($position === false) {
                throw new InvalidArgumentException('The TOTP secret is not valid base32.');
            }

            $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
        }

        $binary = '';

        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) < 8) {
                break;
            }

            $value = (int) bindec($byte);

            if ($value < 0 || $value > 255) {
                continue;
            }

            $binary .= chr($value);
        }

        return $binary;
    }

    public static function code(string $secret, ?int $timestamp = null): string
    {
        $counter = intdiv($timestamp ?? time(), self::PERIOD);
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('N*', 0, $counter), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = (((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff)) % (10 ** self::DIGITS);

        return str_pad((string) $value, self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function verify(string $secret, string $code, ?int $timestamp = null): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $now = $timestamp ?? time();

        for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
            if (hash_equals(self::code($secret, $now + ($offset * self::PERIOD)), $code)) {
                return true;
            }
        }

        return false;
    }

    public static function uri(string $secret, string $account, string $issuer = 'OpenHosting'): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($account),
            rawurlencode($secret),
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD,
        );
    }
}

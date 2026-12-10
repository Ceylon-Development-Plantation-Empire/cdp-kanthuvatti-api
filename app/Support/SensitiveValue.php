<?php

namespace App\Support;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Encrypt (AES-256-GCM), keyed-hash (HMAC-SHA256) and mask sensitive numbers.
 */
final class SensitiveValue
{
    public static function encrypt(string $plain): string
    {
        return self::encrypter()->encryptString(self::normalise($plain));
    }

    public static function decrypt(string $cipher): string
    {
        return self::encrypter()->decryptString($cipher);
    }

    public static function hash(string $plain): string
    {
        return hash_hmac('sha256', self::normalise($plain), self::key('hash_key'));
    }

    public static function last4(string $plain): string
    {
        return substr(self::normalise($plain), -4);
    }

    public static function mask(?string $last4): ?string
    {
        return $last4 === null ? null : 'XXXX XXXX '.$last4;
    }

    private static function normalise(string $plain): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $plain));
    }

    private static function encrypter(): Encrypter
    {
        return new Encrypter(self::key('data_key'), 'aes-256-gcm');
    }

    private static function key(string $name): string
    {
        $configured = config("credin.{$name}");

        if ($configured) {
            return hash('sha256', $configured, true);
        }

        if (app()->isProduction()) {
            throw new RuntimeException("credin.{$name} must be set in production.");
        }

        return hash_hmac('sha256', $name, (string) config('app.key'), true);
    }
}

<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Encrypt (AES-256-GCM), keyed-hash (HMAC-SHA256) and mask sensitive numbers.
 */
final class SensitiveValue
{
    public static function encrypt(string $plain): string
    {
        return config('credin.data_key_id').':'.self::encrypter(self::key('data_key'))->encryptString(self::normalise($plain));
    }

    public static function decrypt(string $cipher): string
    {
        // "keyid:payload". Base64 has no colon, so a value without one predates key ids.
        [$id, $payload] = str_contains($cipher, ':') ? explode(':', $cipher, 2) : [null, $cipher];
        $keys = [config('credin.data_key_id') => self::key('data_key'), ...self::previousKeys()];

        if ($id !== null) {
            return self::encrypter($keys[$id] ?? throw new RuntimeException("Unknown data key id: {$id}"))->decryptString($payload);
        }
        foreach ($keys as $key) {
            try {
                return self::encrypter($key)->decryptString($payload);
            } catch (DecryptException) {
                continue;
            }
        }

        throw new RuntimeException('No configured data key can read this value.');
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

    private static function encrypter(string $key): Encrypter
    {
        return new Encrypter($key, 'aes-256-gcm');
    }

    /** @return array<string, string> */
    private static function previousKeys(): array
    {
        $keys = [];
        foreach (array_filter(explode(',', (string) config('credin.previous_data_keys'))) as $pair) {
            [$id, $secret] = explode(':', trim($pair), 2);
            $keys[$id] = hash('sha256', $secret, true);
        }

        return $keys;
    }

    private static function key(string $name): string
    {
        $configured = config("credin.{$name}");

        if ($configured) {
            return hash('sha256', $configured, true);
        }

        return hash_hmac('sha256', $name, (string) config('app.key'), true);
    }

    /** Called at boot: only local and testing may run on keys derived from APP_KEY. */
    public static function assertConfigured(string $environment): void
    {
        if (in_array($environment, ['local', 'testing'], true)) {
            return;
        }
        foreach (['data_key', 'hash_key'] as $name) {
            if (! config("credin.{$name}")) {
                throw new RuntimeException("credin.{$name} must be set in the {$environment} environment.");
            }
        }
    }
}

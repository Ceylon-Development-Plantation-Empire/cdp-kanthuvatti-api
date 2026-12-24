<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;

/**
 * The extra PIN in front of the activity log. Only its hash is kept, under a settings key that is not in the
 * SettingRegistry, so the settings screens neither show nor change it.
 */
class ActivityPin
{
    private const KEY = 'security.activity_log_pin';

    private const MINUTES = 15;

    public function configured(): bool
    {
        return $this->hash() !== null;
    }

    public function matches(string $pin): bool
    {
        return $this->configured() && Hash::check($pin, $this->hash());
    }

    public function set(string $pin, int $userId): void
    {
        Setting::put(self::KEY, Hash::make($pin), null, $userId);
    }

    /** For one user, for a short time, and void as soon as the PIN changes. */
    public function token(int $userId): array
    {
        $until = now()->addMinutes(self::MINUTES);

        return [
            'token' => Crypt::encrypt(['user' => $userId, 'until' => $until->timestamp, 'pin' => sha1($this->hash())]),
            'expires_at' => $until->toIso8601String(),
        ];
    }

    public function accepts(string $token, int $userId): bool
    {
        try {
            $data = Crypt::decrypt($token);
        } catch (DecryptException) {
            return false;
        }

        return ($data['user'] ?? null) === $userId && ($data['until'] ?? 0) >= now()->timestamp
            && ($data['pin'] ?? '') === sha1((string) $this->hash());
    }

    private function hash(): ?string
    {
        return Setting::whereNull('branch_id')->where('key', self::KEY)->first()?->value;
    }
}

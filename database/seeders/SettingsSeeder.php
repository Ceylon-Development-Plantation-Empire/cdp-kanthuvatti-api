<?php

namespace Database\Seeders;

use App\Models\Settings\Setting;
use App\Services\Settings\SettingResolver;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    /** Adds missing settings with their defaults; values already changed are left alone. */
    public function run(): void
    {
        foreach (SettingResolver::definitions() as $key => [$default]) {
            Setting::firstOrCreate(['scope_type' => 'global', 'scope_id' => null, 'key' => $key], ['value' => $default]);
        }
    }
}

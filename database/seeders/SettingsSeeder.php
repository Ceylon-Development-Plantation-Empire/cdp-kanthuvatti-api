<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Support\SettingRegistry;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    /** Adds missing company settings with their defaults; values already changed are left alone. */
    public function run(): void
    {
        foreach (SettingRegistry::definitions() as $key => [$default]) {
            Setting::firstOrCreate(['branch_id' => null, 'key' => $key], ['value' => $default]);
        }
    }
}

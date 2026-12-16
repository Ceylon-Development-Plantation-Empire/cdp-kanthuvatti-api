<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Makes the default "devadmin" password temporary. DatabaseSeeder is a kit file, so this runs before
 * the kit UserSeeder: it creates the row flagged, and UserSeeder, which resets the password to the
 * default, leaves the flag alone.
 */
class DevAdminSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('users')->updateOrInsert(['username' => 'devadmin'], [
            'email' => 'dev@localhost.com',
            'name' => 'Development Admin',
            'password' => Hash::make('password'),
            'must_change_password' => true,
        ]);
    }
}

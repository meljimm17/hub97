<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database. All seeders are idempotent.
     */
    public function run(): void
    {
        $this->call([
            StaffSeeder::class,
            BilliardTableSeeder::class,
            MenuAndInventorySeeder::class,
            SettingsSeeder::class,
        ]);
    }
}

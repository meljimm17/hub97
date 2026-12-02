<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            'gcash_account_name' => 'Hub 97 Billiards & Restobar',
            'gcash_account_number' => '0917 555 0097',
            'gcash_instructions' => 'Send the exact total amount via GCash Express Send, then enter your 13-digit GCash Reference Number and upload a clear screenshot.',
        ];

        foreach ($defaults as $key => $value) {
            if (! Setting::query()->where('key', $key)->exists()) {
                Setting::query()->create(['key' => $key, 'value' => $value]);
            }
        }
    }
}

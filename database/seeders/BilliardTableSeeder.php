<?php

namespace Database\Seeders;

use App\Enums\TableType;
use App\Models\BilliardTable;
use Illuminate\Database\Seeder;

class BilliardTableSeeder extends Seeder
{
    public function run(): void
    {
        $tables = [
            ['name' => 'Table 1', 'type' => TableType::Standard, 'hourly_rate' => '150.00', 'peak_hourly_rate' => '200.00', 'sort_order' => 1],
            ['name' => 'Table 2', 'type' => TableType::Standard, 'hourly_rate' => '150.00', 'peak_hourly_rate' => '200.00', 'sort_order' => 2],
            ['name' => 'Table 3', 'type' => TableType::Standard, 'hourly_rate' => '150.00', 'peak_hourly_rate' => '200.00', 'sort_order' => 3],
            ['name' => 'VIP 1', 'type' => TableType::Vip, 'hourly_rate' => '250.00', 'peak_hourly_rate' => null, 'sort_order' => 4],
            ['name' => 'VIP 2', 'type' => TableType::Vip, 'hourly_rate' => '250.00', 'peak_hourly_rate' => null, 'sort_order' => 5],
        ];

        foreach ($tables as $data) {
            $existing = BilliardTable::query()->where('name', $data['name'])->first();

            if ($existing === null) {
                BilliardTable::query()->create($data + ['is_active' => true]);
            } else {
                $existing->update([
                    'type' => $data['type'],
                    'peak_hourly_rate' => $existing->peak_hourly_rate ?? $data['peak_hourly_rate'],
                    'sort_order' => $data['sort_order'],
                ]);
            }
        }
    }
}

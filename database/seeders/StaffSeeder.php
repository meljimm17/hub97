<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Demo staff accounts (AGENTS.md §6). Idempotent — safe to re-run.
 */
class StaffSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            ['username' => 'admin', 'password' => 'admin123', 'name' => 'Hub 97 Owner', 'email' => 'owner@hub97.test', 'role' => UserRole::Owner],
            ['username' => 'cashier', 'password' => 'cashier123', 'name' => 'Hub 97 Cashier', 'email' => 'cashier@hub97.test', 'role' => UserRole::Cashier],
            ['username' => 'kitchen', 'password' => 'kitchen123', 'name' => 'Hub 97 Kitchen Chief', 'email' => 'kitchen@hub97.test', 'role' => UserRole::KitchenChief],
        ];

        foreach ($accounts as $account) {
            $user = User::query()->firstOrNew(['username' => $account['username']]);

            $user->forceFill([
                'name' => $account['name'],
                'email' => $account['email'],
                'password' => $account['password'],
                'role' => $account['role'],
                'is_active' => true,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
        }
    }
}

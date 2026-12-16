<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        User::query()->firstOrCreate(
            ['email' => 'admin@example.com'],
            ['name' => 'Mike (Admin)', 'password' => Hash::make('password')],
        );

        User::query()->firstOrCreate(
            ['email' => 'tester@example.com'],
            ['name' => 'Sarah (Tester)', 'password' => Hash::make('password')],
        );

        User::query()->firstOrCreate(
            ['email' => 'dev@example.com'],
            ['name' => 'David (Developer)', 'password' => Hash::make('password')],
        );
    }
}

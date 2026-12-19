<?php

namespace Database\Factories;

use App\Models\TesterProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TesterProfile>
 */
class TesterProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Windows Laptop',
            'device_type' => 'Laptop',
            'operating_system' => 'Windows',
            'browser' => 'Chrome',
            'screen_width' => 1440,
            'screen_height' => 900,
            'language' => 'English',
            'currency' => 'USD',
        ];
    }
}

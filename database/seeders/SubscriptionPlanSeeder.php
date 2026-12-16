<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $plans = [
            [
                'slug' => 'free',
                'name' => 'Free',
                'description' => 'A free organization plan with essential project testing features.',
                'project_limit' => 2,
                'member_limit' => 3,
                'is_free' => true,
                'is_active' => true,
                'sort_order' => 0,
            ],
            [
                'slug' => 'starter',
                'name' => 'Starter',
                'description' => 'For small teams validating a few customer journeys.',
                'project_limit' => 10,
                'member_limit' => 10,
                'is_free' => false,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'slug' => 'growth',
                'name' => 'Growth',
                'description' => 'For organizations running testing across multiple projects.',
                'project_limit' => 50,
                'member_limit' => 50,
                'is_free' => false,
                'is_active' => true,
                'sort_order' => 2,
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::query()->updateOrCreate(
                ['slug' => $plan['slug']],
                $plan,
            );
        }
    }
}

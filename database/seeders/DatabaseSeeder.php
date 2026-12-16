<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            GeographySeeder::class,
            SubscriptionPlanSeeder::class,
            SubscriptionPlanPriceSeeder::class,
        ]);

        if (! app()->isLocal()) {
            return;
        }

        $this->call([
            DemoUserSeeder::class,
            DemoOrganizationSeeder::class,
            DemoProjectSeeder::class,
            DemoTestSessionSeeder::class,
            DemoIssueSeeder::class,
        ]);
    }
}

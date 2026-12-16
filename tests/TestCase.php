<?php

namespace Tests;

use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (Schema::hasTable('subscription_plans')) {
            $this->seed(SubscriptionPlanSeeder::class);
        }
    }
}

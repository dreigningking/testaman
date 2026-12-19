<?php

namespace Database\Seeders;

use App\Models\Country;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoOrganizationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $tester = User::query()->where('email', 'tester@example.com')->firstOrFail();
        $developer = User::query()->where('email', 'dev@example.com')->firstOrFail();
        $nigeria = Country::query()->where('code', 'NG')->firstOrFail();
        $freePlan = SubscriptionPlan::query()->where('slug', 'free')->firstOrFail();
        $freePrice = $freePlan->prices()
            ->whereHas('currency', fn ($query) => $query->where('currency_code', 'NGN'))
            ->first();

        if (! $freePrice) {
            throw new RuntimeException('The NGN free-plan price must be seeded before demo organizations.');
        }

        $organization = Organization::query()->firstOrCreate(
            ['name' => 'Hayim Research Team', 'created_by_id' => $admin->id],
            ['country_id' => $nigeria->id],
        );

        if ($admin->free_organization_claimed_at === null) {
            $admin->forceFill(['free_organization_claimed_at' => now()])->save();
        }

        foreach ([
            [$admin, 'ADMIN'],
            [$tester, 'MEMBER'],
            [$developer, 'MEMBER'],
        ] as [$user, $role]) {
            OrganizationMember::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'user_id' => $user->id],
                ['role' => $role],
            );
        }

        OrganizationSubscription::query()->firstOrCreate(
            ['organization_id' => $organization->id],
            [
                'subscription_plan_id' => $freePlan->id,
                'subscription_plan_price_id' => $freePrice->id,
                'currency_code' => 'NGN',
                'amount_minor' => 0,
                'provider' => 'free',
                'status' => 'active',
                'current_period_start' => now(),
                'auto_renew' => false,
            ],
        );
    }
}

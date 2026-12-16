<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\GeographySeeder;
use Database\Seeders\SubscriptionPlanPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            GeographySeeder::class,
            SubscriptionPlanPriceSeeder::class,
        ]);
    }

    public function test_user_can_create_an_organization_and_becomes_an_admin(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();

        $response = $this->actingAs($user)->post(route('organizations.store'), [
            'name' => 'Acme Research',
            'logo' => 'https://example.com/logo.png',
            'country_id' => Country::where('code', 'US')->value('id'),
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'free')->value('id'),
        ]);
        $organization = Organization::firstOrFail();

        $response->assertRedirect(route('projects.index', ['organization_id' => $organization->id]));
        $this->assertDatabaseHas('organizations', [
            'id' => $organization->id,
            'name' => 'Acme Research',
            'logo' => 'https://example.com/logo.png',
        ]);
        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => 'ADMIN',
        ]);
        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'free')->value('id'),
            'provider' => 'free',
            'status' => 'active',
        ]);
        $this->assertNotNull($user->fresh()->free_organization_claimed_at);
    }

    public function test_user_can_only_claim_the_free_organization_once(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $organization = Organization::create([
            'name' => 'Existing Organization',
            'created_by_id' => $user->id,
        ]);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => 'ADMIN',
        ]);
        $freePlan = SubscriptionPlan::where('slug', 'free')->firstOrFail();
        OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $freePlan->id,
            'provider' => 'free',
            'status' => 'active',
        ]);
        $user->update(['free_organization_claimed_at' => now()]);

        $response = $this->actingAs($user)->from(route('organizations.index'))
            ->post(route('organizations.store'), [
                'name' => 'Second Organization',
                'country_id' => Country::where('code', 'US')->value('id'),
                'subscription_plan_id' => $freePlan->id,
            ]);

        $response->assertSessionHasErrors([
            'subscription_plan_id' => 'The free organization plan can only be claimed once per user.',
        ]);
        $this->assertDatabaseCount('organizations', 1);
    }
}

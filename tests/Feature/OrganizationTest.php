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
use Illuminate\Support\Facades\Http;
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

    public function test_organization_admin_can_update_and_delete_organization_while_non_admin_cannot(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Original Org',
            'created_by_id' => $admin->id,
        ]);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $member->id,
            'role' => 'MEMBER',
        ]);
        OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'free')->value('id'),
            'provider' => 'free',
            'status' => 'active',
        ]);

        $this->actingAs($member)
            ->put(route('organizations.update', $organization->id), ['name' => 'Blocked Rename'])
            ->assertForbidden();

        $this->actingAs($member)
            ->delete(route('organizations.destroy', $organization->id))
            ->assertForbidden();

        $this->actingAs($admin)
            ->put(route('organizations.update', $organization->id), [
                'name' => 'Updated Org',
                'logo' => 'https://example.com/new-logo.png',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('organizations', [
            'id' => $organization->id,
            'name' => 'Updated Org',
            'logo' => 'https://example.com/new-logo.png',
        ]);

        $this->actingAs($admin)
            ->delete(route('organizations.destroy', $organization->id))
            ->assertRedirect(route('organizations.index'));

        $this->assertDatabaseMissing('organizations', ['id' => $organization->id]);
    }

    public function test_country_without_local_paid_plan_price_falls_back_to_usd_checkout(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'ref_gh_usd_fallback',
                    'authorization_url' => 'https://checkout.paystack.test/gh-usd',
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);

        $admin = User::factory()->create();
        $ghana = Country::where('code', 'GH')->firstOrFail();
        $starterPlan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('organizations.store'), [
                'name' => 'Accra QA Team',
                'country_id' => $ghana->id,
                'subscription_plan_id' => $starterPlan->id,
            ])
            ->assertRedirect('https://checkout.paystack.test/gh-usd');

        $this->assertDatabaseHas('organization_subscriptions', [
            'subscription_plan_id' => $starterPlan->id,
            'provider' => 'paystack',
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'status' => 'pending',
        ]);
    }
}

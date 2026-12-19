<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Notifications\OrganizationSubscriptionExpiring;
use App\Notifications\OrganizationSubscriptionPaymentAfterExpiry;
use App\Notifications\OrganizationSubscriptionRenewed;
use App\Notifications\OrganizationSubscriptionUpgraded;
use App\Services\SubscriptionExpiryService;
use App\Services\SubscriptionRenewalService;
use App\Services\SubscriptionWebhookProcessor;
use Database\Seeders\GeographySeeder;
use Database\Seeders\SubscriptionPlanPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationSubscriptionTest extends TestCase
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

    public function test_paid_organization_creation_starts_paystack_checkout_without_claiming_the_free_plan(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'ref_test_123',
                    'authorization_url' => 'https://checkout.paystack.test/session',
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);

        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $plan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        $this->actingAs($admin)
            ->call('POST', route('organizations.store'), [
                'name' => 'Paid Research Team',
                'country_id' => Country::where('code', 'US')->value('id'),
                'subscription_plan_id' => $plan->id,
                'auto_renew' => true,
            ], [], [], ['HTTP_X_INERTIA' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://checkout.paystack.test/session');

        $organization = Organization::firstOrFail();
        $this->get(route('organizations.subscription.show', $organization->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscription.status', 'pending')
                ->where('pendingPlan.name', 'Starter')
            );

        $this->call(
            'POST',
            route('organizations.subscription.checkout', [$organization->id, $plan->id]),
            ['auto_renew' => true],
            [],
            [],
            ['HTTP_X_INERTIA' => 'true'],
        )
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://checkout.paystack.test/session');

        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'subscription_plan_id' => $plan->id,
            'provider' => 'paystack',
            'status' => 'pending',
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'checkout_reference' => 'ref_test_123',
            'checkout_url' => 'https://checkout.paystack.test/session',
        ]);
        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'billing_email' => $admin->email,
        ]);
        $this->assertNotNull(OrganizationSubscription::where('organization_id', $organization->id)
            ->value('auto_renew_consent_at'));
        $this->assertNull($admin->fresh()->free_organization_claimed_at);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.paystack.co/transaction/initialize'
            && ! isset($request['plan'])
            && $request['amount'] === 499
            && $request['currency'] === 'USD'
            && $request['channels'] === ['card']
            && str_ends_with($request['callback_url'], '?checkout=return'));
        Http::assertSentCount(1);
    }

    public function test_paid_plan_prices_are_seeded_without_environment_currency_settings(): void
    {
        $starterPlanId = SubscriptionPlan::where('slug', 'starter')->value('id');
        $growthPlanId = SubscriptionPlan::where('slug', 'growth')->value('id');
        $usdCurrencyId = Country::where('code', 'US')->value('billing_currency_id');
        $ngnCurrencyId = Country::where('code', 'NG')->value('billing_currency_id');
        $ghsCurrencyId = Country::where('code', 'GH')->value('billing_currency_id');

        $this->assertDatabaseHas('subscription_plan_prices', [
            'subscription_plan_id' => $starterPlanId,
            'currency_id' => $usdCurrencyId,
            'amount_minor' => 499,
        ]);
        $this->assertDatabaseHas('subscription_plan_prices', [
            'subscription_plan_id' => $growthPlanId,
            'currency_id' => $ngnCurrencyId,
            'amount_minor' => 799999,
        ]);
        $this->assertDatabaseMissing('subscription_plan_prices', [
            'subscription_plan_id' => $starterPlanId,
            'currency_id' => $ghsCurrencyId,
        ]);
    }

    public function test_checkout_connection_failure_is_reported_without_claiming_success(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::failedConnection(),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $plan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('organizations.store'), [
                'name' => 'Checkout Failure Organization',
                'country_id' => Country::where('code', 'US')->value('id'),
                'subscription_plan_id' => $plan->id,
            ])
            ->assertRedirect(route('organizations.subscription.show', Organization::firstOrFail()->id))
            ->assertSessionHasErrors('billing');

        $this->assertDatabaseHas('organization_subscriptions', [
            'subscription_plan_id' => $plan->id,
            'provider' => 'paystack',
            'status' => 'pending',
        ]);
        $this->assertDatabaseCount('organization_billing_customers', 0);
    }

    public function test_free_plan_remains_current_while_a_paid_upgrade_is_pending(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'ref_upgrade_123',
                    'authorization_url' => 'https://checkout.paystack.test/upgrade',
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $organization = $this->createOrganization($admin);
        $starterPlan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('organizations.subscription.checkout', [$organization->id, $starterPlan->id]))
            ->assertRedirect('https://checkout.paystack.test/upgrade');

        $this->from(route('organizations.subscription.show', $organization->id))
            ->post(route('organizations.subscription.checkout', [
                $organization->id,
                SubscriptionPlan::where('slug', 'growth')->value('id'),
            ]))
            ->assertSessionHasErrors('plan');

        $this->get(route('organizations.subscription.show', $organization->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscription.plan.name', 'Free')
                ->where('pendingPlan.name', 'Starter')
            );
        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'subscription_plan_id' => $starterPlan->id,
            'status' => 'pending',
        ]);
        Http::assertSentCount(1);
    }

    public function test_project_creation_is_rejected_when_the_organization_reaches_its_plan_limit(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $organization = $this->createOrganization($admin);

        foreach (['First project', 'Second project'] as $name) {
            $project = $this->createProject($organization, $admin, $name);
            ProjectMember::create([
                'project_id' => $project->id,
                'user_id' => $admin->id,
                'role' => 'ADMIN',
            ]);
        }

        $this->actingAs($admin)
            ->from(route('projects.index', ['organization_id' => $organization->id]))
            ->post(route('projects.store'), [
                'organization_id' => $organization->id,
                'name' => 'Third project',
                'url' => 'https://example.com',
            ])
            ->assertSessionHasErrors([
                'organization_id' => 'This organization has reached its project limit. Upgrade the plan to create another project.',
            ]);

        $this->assertDatabaseCount('projects', 2);
    }

    public function test_past_due_subscription_allows_access_until_expiry_then_preserves_billing_access(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $organization = $this->createOrganization($admin);
        $organization->subscriptions()
            ->where('provider', 'free')
            ->update(['status' => 'expired']);
        $project = $this->createProject($organization, $admin, 'Expired project');
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        $subscription = $this->createPaidSubscription($organization, [
            'status' => 'past_due',
            'current_period_end' => now()->addDay(),
        ]);

        $this->actingAs($admin)
            ->get(route('projects.show', $project->id))
            ->assertOk();

        $subscription->update(['current_period_end' => now()->subMinute()]);
        $this->get(route('projects.show', $project->id))
            ->assertRedirect(route('organizations.subscription.show', $organization->id));

        $this->get(route('organizations.subscription.show', $organization->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Organizations/Subscription')
                ->where('subscription.status', 'expired')
                ->where('organization.id', $organization->id)
            );
        $this->assertSame('expired', $organization->subscriptions()
            ->where('provider', 'free')
            ->value('status'));
    }

    public function test_eligible_expired_subscription_rolls_back_to_free_and_allows_quota_recovery(): void
    {
        $admin = User::factory()->create(['free_organization_claimed_at' => now()->subYear()]);
        $admin->markEmailAsVerified();
        $organization = $this->createOrganization($admin, memberLimit: 1);
        $freeSubscription = $organization->subscriptions()
            ->where('provider', 'free')
            ->firstOrFail();
        $freeSubscription->plan()->update(['project_limit' => 1]);
        $freeSubscription->update(['status' => 'expired']);
        $this->createPaidSubscription($organization, [
            'status' => 'past_due',
            'current_period_end' => now()->subMinute(),
        ]);

        $member = User::factory()->create();
        $memberSubscription = OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $member->id,
            'role' => 'MEMBER',
        ]);
        $projects = collect(['Recovery project 1', 'Recovery project 2'])
            ->map(function (string $name) use ($organization, $admin): Project {
                $project = $this->createProject($organization, $admin, $name);
                ProjectMember::create([
                    'project_id' => $project->id,
                    'user_id' => $admin->id,
                    'role' => 'ADMIN',
                ]);

                return $project;
            });

        $this->assertSame(1, app(SubscriptionExpiryService::class)->synchronizeDueSubscriptions());

        $this->actingAs($admin)
            ->get(route('projects.show', $projects[0]->id))
            ->assertRedirect(route('organizations.subscription.show', $organization->id));

        $this->delete(route('projects.destroy', $projects[0]->id))
            ->assertRedirect(route('organizations.subscription.show', $organization->id));

        $this->get(route('organizations.members.index', $organization->id))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Members')
                ->where('recoveryMode', true));

        $this->delete(route('organizations.members.destroy', [$organization->id, $memberSubscription->id]))
            ->assertRedirect();

        $this->get(route('projects.show', $projects[1]->id))->assertOk();
        $this->assertSame('active', $freeSubscription->fresh()->status);
        $this->assertSame('expired', $organization->subscriptions()
            ->where('provider', 'paystack')
            ->value('status'));
    }

    public function test_project_invitation_to_an_existing_organization_member_uses_no_extra_seat(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $member = User::factory()->create(['email' => 'member@example.com']);
        $member->markEmailAsVerified();
        $organization = $this->createOrganization($admin, memberLimit: 2);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $member->id,
            'role' => 'MEMBER',
        ]);
        $project = $this->createProject($organization, $admin, 'Existing member project');
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        $invitation = Invitation::create([
            'project_id' => $project->id,
            'email' => $member->email,
            'role' => 'TESTER',
            'invited_by_id' => $admin->id,
            'token' => str()->random(32),
            'status' => 'PENDING',
            'expires_at' => now()->addDays(7),
        ]);

        $this->actingAs($member)
            ->post(route('project-invitations.accept', $invitation->token))
            ->assertRedirect(route('projects.show', $project->id));

        $this->assertDatabaseHas('project_members', [
            'project_id' => $project->id,
            'user_id' => $member->id,
            'role' => 'TESTER',
        ]);
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => 'ACCEPTED',
        ]);
        $this->assertDatabaseCount('organization_members', 2);
    }

    public function test_finance_manager_can_cancel_auto_renewal(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/subscription/disable' => Http::response(['status' => true]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $financeManager = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $financeManager->id,
            'role' => 'FINANCE_MANAGER',
        ]);
        $subscription = $this->createPaidSubscription($organization, [
            'provider_subscription_id' => 'sub_test_123',
            'provider_management_token' => 'authorization_token',
            'current_period_end' => now()->addMonth(),
            'auto_renew' => true,
        ]);

        $this->actingAs($financeManager)
            ->post(route('organizations.subscription.cancel', $organization->id))
            ->assertRedirect();

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'auto_renew' => false,
            'cancel_at_period_end' => true,
        ]);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.paystack.co/subscription/disable'
            && $request['code'] === 'sub_test_123'
            && $request['token'] === 'authorization_token');
    }

    public function test_admin_can_upgrade_an_active_paystack_plan_for_the_prorated_difference(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'ref_upgrade_123',
                    'authorization_url' => 'https://checkout.paystack.test/upgrade',
                ],
            ]),
            'https://api.paystack.co/transaction/verify/ref_upgrade_123' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 13585,
                    'reference' => 'ref_upgrade_123',
                    'status' => 'success',
                    'amount' => 200,
                    'currency' => 'USD',
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        Notification::fake();
        $now = now()->startOfMinute();
        $this->travelTo($now);
        $admin = User::factory()->create();
        $financeManager = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $financeManager->id,
            'role' => 'FINANCE_MANAGER',
        ]);
        $sourceSubscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $this->priceFor('starter', 'USD')->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'current_period_start' => $now->copy()->subDays(10),
            'current_period_end' => $now->copy()->addDays(20),
        ]);
        $originalPeriodStart = $sourceSubscription->current_period_start;
        $originalPeriodEnd = $sourceSubscription->current_period_end;
        $growthPlan = SubscriptionPlan::where('slug', 'growth')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('organizations.subscription.checkout', [$organization->id, $growthPlan->id]))
            ->assertRedirect('https://checkout.paystack.test/upgrade');

        $upgrade = OrganizationSubscription::query()
            ->where('upgrade_from_subscription_id', $sourceSubscription->id)
            ->firstOrFail();
        $this->assertSame(200, $upgrade->amount_minor);
        $this->assertSame('pending', $upgrade->status);
        $this->assertSame('active', $sourceSubscription->fresh()->status);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request['amount'] === 200
            && $request['currency'] === 'USD');

        $this->get(route('organizations.subscription.show', $organization->id)
            .'?checkout=return&reference=ref_upgrade_123')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'confirmed')
                ->where('subscription.plan.name', 'Growth'));

        $upgrade->refresh();
        $this->assertSame(799, $upgrade->amount_minor);
        $this->assertSame($originalPeriodStart->toIso8601String(), $upgrade->current_period_start->toIso8601String());
        $this->assertSame($originalPeriodEnd->toIso8601String(), $upgrade->current_period_end->toIso8601String());
        $this->assertSame('expired', $sourceSubscription->fresh()->status);
        Notification::assertSentTo($admin, OrganizationSubscriptionUpgraded::class);
        Notification::assertSentTo($financeManager, OrganizationSubscriptionUpgraded::class);
    }

    public function test_flutterwave_checkout_uses_country_currency_without_provider_managed_recurring_plan(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'data' => ['link' => 'https://checkout.flutterwave.test/session'],
            ]),
        ]);
        config(['services.flutterwave.secret' => 'flw_test_secret']);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $country = Country::where('code', 'RW')->firstOrFail();
        $organization->update(['country_id' => $country->id]);
        $price = $this->createPrice('starter', $country, null, 2500);

        $this->actingAs($admin)
            ->call(
                'POST',
                route('organizations.subscription.checkout', [
                    $organization->id,
                    SubscriptionPlan::where('slug', 'starter')->value('id'),
                ]),
                ['auto_renew' => true],
                [],
                [],
                ['HTTP_X_INERTIA' => 'true'],
            )
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://checkout.flutterwave.test/session');

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.flutterwave.com/v3/payments'
            && $request['amount'] === '2500'
            && $request['currency'] === 'RWF'
            && ! isset($request['payment_plan'])
            && $request['payment_options'] === 'card'
            && $request['redirect_url'] === route(
                'organizations.subscription.show',
                $organization->id,
            ).'?checkout=return');
        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'subscription_plan_price_id' => $price->id,
            'provider' => 'flutterwave',
            'currency_code' => 'RWF',
            'amount_minor' => 2500,
            'status' => 'pending',
        ]);
        Http::assertSentCount(1);
    }

    public function test_billing_country_updates_the_free_subscription_currency_snapshot(): void
    {
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $nigeria = Country::where('code', 'NG')->firstOrFail();

        $this->actingAs($admin)
            ->patch(route('organizations.subscription.country', $organization->id), [
                'country_id' => $nigeria->id,
            ])
            ->assertRedirect();

        $this->assertSame($nigeria->id, $organization->fresh()->country_id);
        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'provider' => 'free',
            'currency_code' => 'NGN',
            'amount_minor' => 0,
        ]);
    }

    public function test_billing_country_cannot_change_after_paid_checkout_has_started(): void
    {
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $this->createPaidSubscription($organization, [
            'provider' => 'paystack',
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->from(route('organizations.subscription.show', $organization->id))
            ->patch(route('organizations.subscription.country', $organization->id), [
                'country_id' => Country::where('code', 'NG')->value('id'),
            ])
            ->assertSessionHasErrors([
                'country_id' => 'The billing country cannot be changed after a paid subscription checkout has started.',
            ]);

        $this->assertSame(Country::where('code', 'US')->value('id'), $organization->fresh()->country_id);
    }

    public function test_signed_flutterwave_webhook_activates_a_subscription_once_and_updates_provider_customer(): void
    {
        config([
            'services.flutterwave.webhook_secret' => 'flutterwave_webhook_secret',
        ]);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $country = Country::where('code', 'GB')->firstOrFail();
        $price = $this->createPrice('starter', $country, '12345', 1900);
        $organization->update(['country_id' => $country->id]);
        $pendingSubscription = OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $price->subscription_plan_id,
            'subscription_plan_price_id' => $price->id,
            'currency_code' => 'GBP',
            'amount_minor' => 1900,
            'provider' => 'flutterwave',
            'checkout_reference' => 'tx_flutterwave_123',
            'status' => 'pending',
        ]);
        $payload = json_encode([
            'event' => 'charge.completed',
            'data' => [
                'id' => 98765,
                'tx_ref' => 'tx_flutterwave_123',
                'subscription_id' => 'flw_sub_123',
                'payment_plan' => 12345,
                'customer' => ['id' => 'flw_customer_123'],
                'status' => 'successful',
                'amount' => '19.00',
                'currency' => 'GBP',
                'created_at' => now()->toIso8601String(),
                'meta' => ['organization_subscription_id' => $pendingSubscription->id],
            ],
        ], JSON_THROW_ON_ERROR);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_VERIF_HASH' => 'flutterwave_webhook_secret',
        ];

        $this->call('POST', route('flutterwave.webhook'), [], [], [], $server, $payload)->assertOk();
        $this->call('POST', route('flutterwave.webhook'), [], [], [], $server, $payload)->assertOk();

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $pendingSubscription->id,
            'provider_subscription_id' => 'flw_sub_123',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('organization_billing_customers', [
            'organization_id' => $organization->id,
            'provider' => 'flutterwave',
            'provider_customer_id' => 'flw_customer_123',
        ]);
        $this->assertDatabaseCount('payment_webhook_events', 1);
    }

    public function test_signed_paystack_webhook_activates_the_matching_subscription_once(): void
    {
        config(['services.paystack.webhook_secret' => 'paystack_webhook_secret']);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $price = $this->priceFor('starter', 'USD');
        $price->update(['provider_plan_id' => 'plan_starter_usd']);
        $subscription = OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $price->subscription_plan_id,
            'subscription_plan_price_id' => $price->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'provider' => 'paystack',
            'checkout_reference' => 'ref_paystack_123',
            'auto_renew_consent_at' => now(),
            'status' => 'pending',
        ]);
        $payload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'id' => 12345,
                'reference' => 'ref_paystack_123',
                'amount' => 499,
                'currency' => 'USD',
                'subscription_code' => 'SUB_paystack_123',
                'email_token' => 'management-token',
                'authorization' => [
                    'authorization_code' => 'AUTH_paystack_123',
                    'reusable' => true,
                ],
                'customer' => ['customer_code' => 'CUS_paystack_123'],
                'plan' => ['plan_code' => 'plan_starter_usd'],
                'metadata' => ['organization_subscription_id' => $subscription->id],
                'next_payment_date' => now()->addMonth()->toIso8601String(),
            ],
        ], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha512', $payload, 'paystack_webhook_secret');
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
        ];

        $this->call('POST', route('paystack.webhook'), [], [], [], $server, $payload)->assertOk();
        $this->call('POST', route('paystack.webhook'), [], [], [], $server, $payload)->assertOk();

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'provider_subscription_id' => 'SUB_paystack_123',
            'status' => 'active',
            'auto_renew' => true,
        ]);
        $this->assertSame('management-token', $subscription->fresh()->provider_management_token);
        $this->assertDatabaseHas('organization_billing_customers', [
            'organization_id' => $organization->id,
            'provider' => 'paystack',
            'provider_customer_id' => 'CUS_paystack_123',
        ]);
        $this->assertDatabaseCount('payment_webhook_events', 1);
    }

    public function test_paystack_return_verifies_a_successful_payment_and_activates_the_subscription(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_paystack_return' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 13579,
                    'reference' => 'ref_paystack_return',
                    'status' => 'success',
                    'amount' => 499,
                    'currency' => 'USD',
                    'subscription_code' => 'SUB_return_123',
                    'email_token' => 'return-management-token',
                    'authorization' => [
                        'authorization_code' => 'AUTH_return_123',
                        'reusable' => true,
                    ],
                    'customer' => ['customer_code' => 'CUS_return_123'],
                    'paid_at' => now()->toIso8601String(),
                    'next_payment_date' => now()->addMonth()->toIso8601String(),
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPendingPaystackSubscription(
            $organization,
            'ref_paystack_return',
            ['auto_renew_consent_at' => now()],
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&reference=ref_paystack_return')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'confirmed')
                ->where('subscription.status', 'active')
                ->where('pendingPlan', null));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'provider_subscription_id' => 'SUB_return_123',
            'status' => 'active',
            'auto_renew' => true,
            'currency_code' => 'USD',
            'amount_minor' => 499,
        ]);
        $this->assertSame('return-management-token', $subscription->fresh()->provider_management_token);
        $this->assertDatabaseHas('organization_billing_customers', [
            'organization_id' => $organization->id,
            'provider' => 'paystack',
            'provider_customer_id' => 'CUS_return_123',
        ]);
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.paystack.co/transaction/verify/ref_paystack_return');
    }

    public function test_paystack_only_enables_auto_renewal_after_a_reusable_authorization_is_verified(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_paystack_auto_renew' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 13580,
                    'reference' => 'ref_paystack_auto_renew',
                    'status' => 'success',
                    'amount' => 499,
                    'currency' => 'USD',
                    'authorization' => [
                        'authorization_code' => 'AUTH_reusable_123',
                        'reusable' => true,
                    ],
                    'customer' => [
                        'customer_code' => 'CUS_auto_renew',
                        'email' => 'billing@example.test',
                    ],
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPendingPaystackSubscription($organization, 'ref_paystack_auto_renew', [
            'billing_email' => $admin->email,
            'auto_renew_consent_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&reference=ref_paystack_auto_renew')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'confirmed')
                ->where('subscription.auto_renew', true));

        $this->assertSame('AUTH_reusable_123', $subscription->fresh()->provider_authorization_code);
        $this->assertSame('billing@example.test', $subscription->fresh()->billing_email);
    }

    public function test_paystack_does_not_enable_auto_renewal_without_a_reusable_authorization(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_paystack_one_time' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 13581,
                    'reference' => 'ref_paystack_one_time',
                    'status' => 'success',
                    'amount' => 499,
                    'currency' => 'USD',
                    'authorization' => [
                        'authorization_code' => 'AUTH_not_reusable',
                        'reusable' => false,
                    ],
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPendingPaystackSubscription($organization, 'ref_paystack_one_time', [
            'billing_email' => $admin->email,
            'auto_renew_consent_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&reference=ref_paystack_one_time')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'confirmed')
                ->where('subscription.auto_renew', false));

        $this->assertNull($subscription->fresh()->provider_authorization_code);
    }

    public function test_manual_renewal_notifies_billing_managers_after_payment_is_verified(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'ref_manual_renewal',
                    'authorization_url' => 'https://checkout.paystack.test/manual-renewal',
                ],
            ]),
            'https://api.paystack.co/transaction/verify/ref_manual_renewal' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 13582,
                    'reference' => 'ref_manual_renewal',
                    'status' => 'success',
                    'amount' => 499,
                    'currency' => 'USD',
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        Notification::fake();
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $financeManager = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $financeManager->id,
            'role' => 'FINANCE_MANAGER',
        ]);
        $expiredSubscription = $this->createPaidSubscription($organization, [
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'current_period_end' => now()->subDay(),
            'status' => 'expired',
        ]);
        $plan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('organizations.subscription.checkout', [$organization->id, $plan->id]))
            ->assertRedirect('https://checkout.paystack.test/manual-renewal');

        $renewal = OrganizationSubscription::where('checkout_reference', 'ref_manual_renewal')->firstOrFail();
        $this->assertSame($expiredSubscription->id, $renewal->renewal_for_subscription_id);

        $this->get(route('organizations.subscription.show', $organization->id)
            .'?checkout=return&reference=ref_manual_renewal')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'confirmed')
                ->where('subscription.status', 'active'));

        Notification::assertSentTo($admin, OrganizationSubscriptionRenewed::class);
        Notification::assertSentTo($financeManager, OrganizationSubscriptionRenewed::class);
    }

    public function test_manual_renewal_is_available_exactly_three_days_before_expiry_and_preserves_the_period_anchor(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'ref_early_manual_renewal',
                    'authorization_url' => 'https://checkout.paystack.test/early-renewal',
                ],
            ]),
            'https://api.paystack.co/transaction/verify/ref_early_manual_renewal' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 13584,
                    'reference' => 'ref_early_manual_renewal',
                    'status' => 'success',
                    'amount' => 499,
                    'currency' => 'USD',
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        $this->travelTo('2026-03-01 10:00:00');
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $sourceSubscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $this->priceFor('starter', 'USD')->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'current_period_start' => now()->subDays(27),
            'current_period_end' => now()->addDays(3),
        ]);
        $outsideWindowOrganization = $this->createOrganization($admin);
        $this->createPaidSubscription($outsideWindowOrganization, [
            'subscription_plan_price_id' => $this->priceFor('starter', 'USD')->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'current_period_start' => now()->subDays(27),
            'current_period_end' => now()->addDays(3)->addSecond(),
        ]);
        $starterPlan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('organizations.subscription.checkout', [
                $outsideWindowOrganization->id,
                $starterPlan->id,
            ]))
            ->assertSessionHasErrors([
                'plan' => 'Manual renewal is available during the final three days of the billing period.',
            ]);

        $this->post(route('organizations.subscription.checkout', [$organization->id, $starterPlan->id]))
            ->assertRedirect('https://checkout.paystack.test/early-renewal');
        $renewal = OrganizationSubscription::query()
            ->where('renewal_for_subscription_id', $sourceSubscription->id)
            ->firstOrFail();

        $this->get(route('organizations.subscription.show', $organization->id)
            .'?checkout=return&reference=ref_early_manual_renewal')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'confirmed')
                ->where('subscription.status', 'active'));

        $this->assertSame('2026-03-04 10:00:00', $renewal->fresh()->current_period_start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-04 10:00:00', $renewal->fresh()->current_period_end->format('Y-m-d H:i:s'));
        Http::assertSentCount(2);
    }

    public function test_automatic_renewal_charges_once_within_24_hours_and_notifies_billing_managers(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $now = now()->startOfMinute();
        $this->travelTo($now);
        $renewalReference = null;
        Http::fake(function (ClientRequest $request) use (&$renewalReference, $now) {
            if ($request->url() === 'https://api.paystack.co/transaction/charge_authorization') {
                $renewalReference = $request['reference'];

                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 13583,
                        'reference' => $renewalReference,
                    ],
                ]);
            }

            if (is_string($renewalReference)
                && $request->url() === 'https://api.paystack.co/transaction/verify/'.$renewalReference) {
                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 13583,
                        'reference' => $renewalReference,
                        'status' => 'success',
                        'amount' => 499,
                        'currency' => 'USD',
                        'paid_at' => $now->toIso8601String(),
                    ],
                ]);
            }

            return Http::response([], 404);
        });
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $financeManager = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $financeManager->id,
            'role' => 'FINANCE_MANAGER',
        ]);
        $subscription = $this->createPaidSubscription($organization, [
            'billing_email' => $admin->email,
            'provider_authorization_code' => 'AUTH_auto_renew_123',
            'auto_renew_consent_at' => $now->copy()->subMonth(),
            'current_period_end' => $now->copy()->addHours(12),
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'auto_renew' => true,
        ]);
        $outsideWindowOrganization = $this->createOrganization(User::factory()->create());
        $outsideWindowSubscription = $this->createPaidSubscription($outsideWindowOrganization, [
            'billing_email' => 'outside@example.test',
            'provider_authorization_code' => 'AUTH_outside_123',
            'auto_renew_consent_at' => $now->copy()->subMonth(),
            'current_period_end' => $now->copy()->addHours(25),
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'auto_renew' => true,
        ]);

        $renewalService = app(SubscriptionRenewalService::class);
        $this->assertSame(1, $renewalService->initiateDueRenewals());

        $renewal = OrganizationSubscription::where('renewal_for_subscription_id', $subscription->id)->firstOrFail();
        $this->assertSame('active', $renewal->status);
        $this->assertSame('expired', $subscription->fresh()->status);
        $this->assertSame('active', $outsideWindowSubscription->fresh()->status);
        $this->assertSame(0, $renewalService->initiateDueRenewals());
        Notification::assertSentTo($admin, OrganizationSubscriptionRenewed::class);
        Notification::assertSentTo($financeManager, OrganizationSubscriptionRenewed::class);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.paystack.co/transaction/charge_authorization'
            && $request['authorization_code'] === 'AUTH_auto_renew_123'
            && $request['amount'] === 499
            && $request['currency'] === 'USD'
            && $request['email'] === $admin->email);
        Http::assertSentCount(2);
    }

    public function test_flutterwave_automatic_renewal_charges_the_saved_token_and_verifies_the_result(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $now = now()->startOfMinute();
        $this->travelTo($now);
        $renewalReference = null;
        Http::fake(function (ClientRequest $request) use (&$renewalReference, $now) {
            if ($request->url() === 'https://api.flutterwave.com/v3/tokenized-charges') {
                $renewalReference = $request['tx_ref'];

                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'id' => 98701,
                        'tx_ref' => $renewalReference,
                    ],
                ]);
            }

            if ($request->url() === 'https://api.flutterwave.com/v3/transactions/98701/verify') {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'id' => 98701,
                        'tx_ref' => $renewalReference,
                        'status' => 'successful',
                        'amount' => '2500',
                        'currency' => 'RWF',
                        'created_at' => $now->toIso8601String(),
                    ],
                ]);
            }

            return Http::response([], 404);
        });
        config(['services.flutterwave.secret' => 'flw_test_secret']);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $country = Country::where('code', 'RW')->firstOrFail();
        $organization->update(['country_id' => $country->id]);
        $price = $this->createPrice('starter', $country, null, 2500);
        $subscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $price->id,
            'provider' => 'flutterwave',
            'billing_email' => $admin->email,
            'provider_authorization_code' => 'FLW_TOKEN_123',
            'auto_renew_consent_at' => $now->copy()->subMonth(),
            'current_period_end' => $now->copy()->addHours(12),
            'currency_code' => 'RWF',
            'amount_minor' => 2500,
            'auto_renew' => true,
        ]);

        $this->assertSame(1, app(SubscriptionRenewalService::class)->initiateDueRenewals());

        $renewal = OrganizationSubscription::where('renewal_for_subscription_id', $subscription->id)->firstOrFail();
        $this->assertSame('active', $renewal->status);
        $this->assertSame('expired', $subscription->fresh()->status);
        Notification::assertSentTo($admin, OrganizationSubscriptionRenewed::class);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.flutterwave.com/v3/tokenized-charges'
            && $request['token'] === 'FLW_TOKEN_123'
            && $request['amount'] === '2500'
            && $request['currency'] === 'RWF'
            && $request['country'] === 'RW'
            && $request['email'] === $admin->email);
        Http::assertSentCount(2);
    }

    public function test_automatic_renewal_retries_every_four_hours_and_stops_at_expiry(): void
    {
        Http::preventStrayRequests();
        $chargeCount = 0;
        Http::fake(function (ClientRequest $request) use (&$chargeCount) {
            if ($request->url() === 'https://api.paystack.co/transaction/charge_authorization') {
                $chargeCount++;

                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 14000 + $chargeCount,
                        'reference' => $request['reference'],
                    ],
                ]);
            }

            if (str_starts_with($request->url(), 'https://api.paystack.co/transaction/verify/')) {
                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 14000 + $chargeCount,
                        'reference' => basename($request->url()),
                        'status' => 'failed',
                    ],
                ]);
            }

            return Http::response([], 404);
        });
        config(['services.paystack.secret' => 'sk_test_123']);
        $this->travelTo('2026-03-01 10:00:00');
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $price = $this->priceFor('starter', 'USD');
        $expiry = now()->addHours(25);
        $subscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $price->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'billing_email' => $admin->email,
            'provider_authorization_code' => 'AUTH_retry_123',
            'auto_renew_consent_at' => now()->subMonth(),
            'current_period_start' => now()->subMonth(),
            'current_period_end' => $expiry,
            'auto_renew' => true,
        ]);
        $renewalService = app(SubscriptionRenewalService::class);

        $this->assertSame(0, $renewalService->initiateDueRenewals());
        $this->travelTo($expiry->copy()->subDay());
        $this->assertSame(1, $renewalService->initiateDueRenewals());
        $firstAttempt = $subscription->renewalAttempts()->firstOrFail();
        $this->assertSame('cancelled', $firstAttempt->status);

        $this->travelTo(now()->addHours(4));
        $this->assertSame(1, $renewalService->initiateDueRenewals());
        $attempts = $subscription->renewalAttempts()->orderBy('id')->get();
        $this->assertCount(2, $attempts);
        $this->assertNotSame($attempts[0]->checkout_reference, $attempts[1]->checkout_reference);

        $this->travelTo($expiry);
        $this->assertSame(0, $renewalService->initiateDueRenewals());
        Http::assertSentCount(4);
    }

    public function test_automatic_renewal_waits_for_a_pending_payment_to_be_verified_before_retrying(): void
    {
        Http::preventStrayRequests();
        $renewalReference = null;
        Http::fake(function (ClientRequest $request) use (&$renewalReference) {
            if ($request->url() === 'https://api.paystack.co/transaction/charge_authorization') {
                $renewalReference = $request['reference'];

                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 14101,
                        'reference' => $renewalReference,
                    ],
                ]);
            }

            if (str_starts_with($request->url(), 'https://api.paystack.co/transaction/verify/')) {
                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 14101,
                        'reference' => $renewalReference,
                        'status' => 'pending',
                    ],
                ]);
            }

            return Http::response([], 404);
        });
        config(['services.paystack.secret' => 'sk_test_123']);
        $this->travelTo('2026-03-01 10:00:00');
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $price = $this->priceFor('starter', 'USD');
        $subscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $price->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'billing_email' => $admin->email,
            'provider_authorization_code' => 'AUTH_pending_123',
            'auto_renew_consent_at' => now()->subMonth(),
            'current_period_start' => now()->subMonth(),
            'current_period_end' => now()->addDay(),
            'auto_renew' => true,
        ]);
        $renewalService = app(SubscriptionRenewalService::class);

        $this->assertSame(1, $renewalService->initiateDueRenewals());
        $attempt = $subscription->renewalAttempts()->firstOrFail();
        $this->assertSame('pending', $attempt->status);

        $this->travelTo(now()->addHours(4));
        $this->assertSame(0, $renewalService->initiateDueRenewals());
        $this->assertCount(1, $subscription->renewalAttempts()->get());
        Http::assertSentCount(2);
    }

    public function test_automatic_renewal_confirmed_after_expiry_does_not_restore_the_paid_plan(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->travelTo('2026-03-01 10:00:00');
        Http::fake([
            'https://api.paystack.co/transaction/verify/orgrenew_late_123' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 14102,
                    'reference' => 'orgrenew_late_123',
                    'status' => 'success',
                    'amount' => 499,
                    'currency' => 'USD',
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create(['free_organization_claimed_at' => now()->subYear()]);
        $organization = $this->createOrganization($admin);
        $price = $this->priceFor('starter', 'USD');
        $freeSubscription = $organization->subscriptions()
            ->where('provider', 'free')
            ->firstOrFail();
        $freeSubscription->update(['status' => 'expired']);
        $sourceSubscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $price->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'status' => 'expired',
            'current_period_start' => now()->subMonth(),
            'current_period_end' => now()->subMinute(),
        ]);
        $renewalAttempt = $organization->subscriptions()->create([
            'subscription_plan_id' => $price->subscription_plan_id,
            'subscription_plan_price_id' => $price->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'provider' => 'paystack',
            'checkout_reference' => 'orgrenew_late_123',
            'renewal_for_subscription_id' => $sourceSubscription->id,
            'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&reference=orgrenew_late_123')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'expired'));

        $this->assertSame('expired', $renewalAttempt->fresh()->status);
        $this->assertSame('expired', $sourceSubscription->fresh()->status);
        $this->assertSame('active', $freeSubscription->fresh()->status);
        Notification::assertSentTo($admin, OrganizationSubscriptionPaymentAfterExpiry::class);
    }

    public function test_upgrade_confirmed_after_expiry_does_not_activate_the_upgraded_plan(): void
    {
        Notification::fake();
        $this->travelTo('2026-03-01 10:00:00');
        $admin = User::factory()->create(['free_organization_claimed_at' => now()->subYear()]);
        $organization = $this->createOrganization($admin);
        $starterPrice = $this->priceFor('starter', 'USD');
        $growthPrice = $this->priceFor('growth', 'USD');
        $sourceSubscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $starterPrice->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'status' => 'expired',
            'current_period_start' => now()->subMonth(),
            'current_period_end' => now()->subMinute(),
        ]);
        $upgradeAttempt = $organization->subscriptions()->create([
            'subscription_plan_id' => $growthPrice->subscription_plan_id,
            'subscription_plan_price_id' => $growthPrice->id,
            'currency_code' => 'USD',
            'amount_minor' => 200,
            'provider' => 'paystack',
            'checkout_reference' => 'ref_late_upgrade',
            'upgrade_from_subscription_id' => $sourceSubscription->id,
            'status' => 'pending',
        ]);

        app(SubscriptionWebhookProcessor::class)->process('paystack', [
            'id' => 'verification:late-upgrade',
            'type' => 'transaction.verify',
            'local_subscription_id' => $upgradeAttempt->id,
            'checkout_reference' => 'ref_late_upgrade',
            'status' => 'active',
            'currency_code' => 'USD',
            'amount_minor' => 200,
        ]);

        $this->assertSame('expired', $upgradeAttempt->fresh()->status);
        $this->assertSame('active', $organization->subscriptions()
            ->where('provider', 'free')
            ->value('status'));
        Notification::assertSentTo($admin, OrganizationSubscriptionPaymentAfterExpiry::class);
    }

    public function test_paystack_return_marks_an_abandoned_checkout_cancelled(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_paystack_abandoned' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 24680,
                    'reference' => 'ref_paystack_abandoned',
                    'status' => 'abandoned',
                    'amount' => 499,
                    'currency' => 'USD',
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPendingPaystackSubscription(
            $organization,
            'ref_paystack_abandoned',
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&reference=ref_paystack_abandoned')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'cancelled')
                ->where('pendingPlan', null));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_paystack_return_keeps_a_processing_payment_pending(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_paystack_pending' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 97531,
                    'reference' => 'ref_paystack_pending',
                    'status' => 'pending',
                    'amount' => 499,
                    'currency' => 'USD',
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPendingPaystackSubscription(
            $organization,
            'ref_paystack_pending',
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&reference=ref_paystack_pending')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'pending')
                ->where('pendingPlan.name', 'Starter'));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseCount('payment_webhook_events', 0);
    }

    public function test_paystack_return_does_not_activate_a_payment_with_a_mismatched_amount(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_paystack_mismatch' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 11223,
                    'reference' => 'ref_paystack_mismatch',
                    'status' => 'success',
                    'amount' => 500,
                    'currency' => 'USD',
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPendingPaystackSubscription(
            $organization,
            'ref_paystack_mismatch',
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&reference=ref_paystack_mismatch')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'verification_pending')
                ->where('subscription.status', 'active'));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'status' => 'pending',
        ]);
    }

    public function test_paystack_return_does_not_verify_a_reference_from_another_organization(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_other_organization' => Http::response([]),
        ]);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $otherOrganization = $this->createOrganization($admin);
        $subscription = $this->createPendingPaystackSubscription(
            $organization,
            'ref_other_organization',
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $otherOrganization->id)
                .'?checkout=return&reference=ref_other_organization')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'verification_pending'));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'status' => 'pending',
        ]);
        Http::assertNothingSent();
    }

    public function test_flutterwave_return_verifies_a_successful_payment_and_activates_the_subscription(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.flutterwave.com/v3/transactions/98765/verify' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 98765,
                    'tx_ref' => 'tx_flutterwave_return',
                    'status' => 'successful',
                    'amount' => '19.00',
                    'currency' => 'GBP',
                    'payment_plan' => 12345,
                    'subscription_id' => 'flw_sub_return',
                    'customer' => ['id' => 54321],
                    'created_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        config(['services.flutterwave.secret' => 'flw_test_secret']);

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $country = Country::where('code', 'GB')->firstOrFail();
        $organization->update(['country_id' => $country->id]);
        $price = $this->createPrice('starter', $country, '12345', 1900);
        $subscription = $this->createPendingFlutterwaveSubscription(
            $organization,
            $price,
            'tx_flutterwave_return',
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&tx_ref=tx_flutterwave_return&transaction_id=98765')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'confirmed')
                ->where('subscription.status', 'active')
                ->where('pendingPlan', null));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'provider_subscription_id' => 'flw_sub_return',
            'status' => 'active',
            'currency_code' => 'GBP',
            'amount_minor' => 1900,
        ]);
        $this->assertDatabaseHas('organization_billing_customers', [
            'organization_id' => $organization->id,
            'provider' => 'flutterwave',
            'provider_customer_id' => '54321',
        ]);
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.flutterwave.com/v3/transactions/98765/verify');
    }

    public function test_flutterwave_return_marks_a_failed_payment_cancelled(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.flutterwave.com/v3/transactions/98766/verify' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 98766,
                    'tx_ref' => 'tx_flutterwave_failed',
                    'status' => 'failed',
                    'amount' => '19.00',
                    'currency' => 'GBP',
                ],
            ]),
        ]);
        config(['services.flutterwave.secret' => 'flw_test_secret']);

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $country = Country::where('code', 'GB')->firstOrFail();
        $organization->update(['country_id' => $country->id]);
        $price = $this->createPrice('starter', $country, '12345', 1900);
        $subscription = $this->createPendingFlutterwaveSubscription(
            $organization,
            $price,
            'tx_flutterwave_failed',
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&tx_ref=tx_flutterwave_failed&transaction_id=98766')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'cancelled')
                ->where('pendingPlan', null));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_flutterwave_return_keeps_a_checkout_pending_when_no_transaction_is_found_yet(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.flutterwave.com/v3/transactions*tx_ref=tx_flutterwave_not_found' => Http::response([
                'status' => 'success',
                'data' => [],
            ]),
        ]);
        config(['services.flutterwave.secret' => 'flw_test_secret']);

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $country = Country::where('code', 'GB')->firstOrFail();
        $organization->update(['country_id' => $country->id]);
        $price = $this->createPrice('starter', $country, '12345', 1900);
        $subscription = $this->createPendingFlutterwaveSubscription(
            $organization,
            $price,
            'tx_flutterwave_not_found',
        );

        $this->actingAs($admin)
            ->get(route('organizations.subscription.show', $organization->id)
                .'?checkout=return&tx_ref=tx_flutterwave_not_found')
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkoutState', 'pending')
                ->where('pendingPlan.name', 'Starter'));

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseCount('payment_webhook_events', 0);
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api.flutterwave.com/v3/transactions?')
            && str_contains($request->url(), 'tx_ref=tx_flutterwave_not_found'));
    }

    public function test_scheduled_command_verifies_pending_checkouts_by_provider_after_15_minutes(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/verify/ref_paystack_old' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 31415,
                    'reference' => 'ref_paystack_old',
                    'status' => 'success',
                    'amount' => 499,
                    'currency' => 'USD',
                ],
            ]),
            'https://api.flutterwave.com/v3/transactions*tx_ref=tx_flutterwave_old' => Http::response([
                'status' => 'success',
                'data' => [
                    ['id' => 24681, 'tx_ref' => 'tx_flutterwave_old', 'status' => 'successful'],
                ],
            ]),
            'https://api.flutterwave.com/v3/transactions/24681/verify' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 24681,
                    'tx_ref' => 'tx_flutterwave_old',
                    'status' => 'successful',
                    'amount' => '19.00',
                    'currency' => 'GBP',
                    'payment_plan' => 12345,
                    'subscription_id' => 'flw_sub_old',
                ],
            ]),
        ]);
        config([
            'services.paystack.secret' => 'sk_test_123',
            'services.flutterwave.secret' => 'flw_test_secret',
        ]);
        $this->travelTo(now()->startOfMinute());

        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $oldSubscription = $this->createPendingPaystackSubscription(
            $organization,
            'ref_paystack_old',
        );
        $otherOrganization = $this->createOrganization(User::factory()->create());
        $recentSubscription = $this->createPendingPaystackSubscription(
            $otherOrganization,
            'ref_paystack_recent',
        );
        $flutterwaveCountry = Country::where('code', 'GB')->firstOrFail();
        $flutterwavePrice = $this->createPrice('starter', $flutterwaveCountry, '12345', 1900);
        $flutterwaveOrganization = $this->createOrganization(User::factory()->create());
        $flutterwaveOrganization->update(['country_id' => $flutterwaveCountry->id]);
        $oldFlutterwaveSubscription = $this->createPendingFlutterwaveSubscription(
            $flutterwaveOrganization,
            $flutterwavePrice,
            'tx_flutterwave_old',
        );
        $recentFlutterwaveOrganization = $this->createOrganization(User::factory()->create());
        $recentFlutterwaveOrganization->update(['country_id' => $flutterwaveCountry->id]);
        $recentFlutterwaveSubscription = $this->createPendingFlutterwaveSubscription(
            $recentFlutterwaveOrganization,
            $flutterwavePrice,
            'tx_flutterwave_recent',
        );
        OrganizationSubscription::query()->whereKey($oldSubscription->id)
            ->update(['updated_at' => now()->subMinutes(16)]);
        OrganizationSubscription::query()->whereKey($recentSubscription->id)
            ->update(['updated_at' => now()->subMinutes(14)]);
        OrganizationSubscription::query()->whereKey($oldFlutterwaveSubscription->id)
            ->update(['updated_at' => now()->subMinutes(16)]);
        OrganizationSubscription::query()->whereKey($recentFlutterwaveSubscription->id)
            ->update(['updated_at' => now()->subMinutes(14)]);

        $this->assertSame(now()->subMinutes(16)->timestamp, $oldSubscription->fresh()->updated_at->timestamp);

        $exitCode = Artisan::call('app:verify-pending-subscriptions');

        $this->assertSame(0, $exitCode);
        Http::assertSentCount(3);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://api.paystack.co/transaction/verify/ref_paystack_old');
        Http::assertSent(fn (ClientRequest $request): bool => str_starts_with(
            $request->url(),
            'https://api.flutterwave.com/v3/transactions?',
        ) && str_contains($request->url(), 'from=')
            && str_contains($request->url(), 'to=')
            && str_contains($request->url(), 'tx_ref=tx_flutterwave_old'));
        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://api.flutterwave.com/v3/transactions/24681/verify');
        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $oldSubscription->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $recentSubscription->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $oldFlutterwaveSubscription->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $recentFlutterwaveSubscription->id,
            'status' => 'pending',
        ]);
    }

    public function test_invalid_paystack_webhook_signature_is_rejected_without_processing_event(): void
    {
        config(['services.paystack.webhook_secret' => 'paystack_webhook_secret']);
        $payload = json_encode([
            'event' => 'charge.success',
            'data' => ['id' => 12345],
        ], JSON_THROW_ON_ERROR);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => 'invalid',
        ];

        $this->call('POST', route('paystack.webhook'), [], [], [], $server, $payload)
            ->assertBadRequest();

        $this->assertDatabaseCount('payment_webhook_events', 0);
    }

    public function test_member_without_billing_permissions_cannot_change_auto_renewal(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $member->id,
            'role' => 'MEMBER',
        ]);
        $this->createPaidSubscription($organization, [
            'provider_subscription_id' => 'sub_test_123',
            'current_period_end' => now()->addMonth(),
            'auto_renew' => true,
        ]);

        $this->actingAs($member)
            ->post(route('organizations.subscription.cancel', $organization->id))
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_cancellation_and_resumption_of_app_managed_auto_renewal_do_not_call_gateway(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPaidSubscription($organization, [
            'subscription_plan_price_id' => $this->priceFor('starter', 'USD')->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'provider_authorization_code' => 'AUTH_resume_123',
            'auto_renew_consent_at' => now()->subMonth(),
            'current_period_end' => now()->addMonth(),
            'auto_renew' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('organizations.subscription.cancel', $organization->id))
            ->assertSessionHas('success');

        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertTrue($subscription->fresh()->cancel_at_period_end);

        $this->post(route('organizations.subscription.resume', $organization->id))
            ->assertSessionHas('success');

        $this->assertTrue($subscription->fresh()->auto_renew);
        $this->assertFalse($subscription->fresh()->cancel_at_period_end);
        Http::assertNothingSent();
    }

    public function test_expiry_command_notifies_billing_managers_once(): void
    {
        Notification::fake();
        $this->travelTo(now()->startOfDay());
        $admin = User::factory()->create();
        $financeManager = User::factory()->create();
        $organization = $this->createOrganization($admin);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $financeManager->id,
            'role' => 'FINANCE_MANAGER',
        ]);
        $subscription = $this->createPaidSubscription($organization, [
            'current_period_end' => now()->addDays(3),
            'auto_renew' => false,
        ]);

        Artisan::call('app:send-subscription-expiry-notices');
        Artisan::call('app:send-subscription-expiry-notices');

        Notification::assertSentTo($admin, OrganizationSubscriptionExpiring::class);
        Notification::assertSentTo($financeManager, OrganizationSubscriptionExpiring::class);
        $this->assertNotNull($subscription->fresh()->expiry_notice_sent_at);
    }

    public function test_expiry_command_still_notifies_when_expiry_is_within_three_days_after_a_scheduler_gap(): void
    {
        Notification::fake();
        $this->travelTo(now()->startOfDay());
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $subscription = $this->createPaidSubscription($organization, [
            'current_period_end' => now()->addDays(2),
            'auto_renew' => false,
        ]);

        Artisan::call('app:send-subscription-expiry-notices');

        Notification::assertSentTo($admin, OrganizationSubscriptionExpiring::class);
        $this->assertNotNull($subscription->fresh()->expiry_notice_sent_at);
    }

    public function test_verify_pending_command_cancels_abandoned_checkout_after_expiry_grace_period(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.flutterwave.com/v3/transactions*tx_ref=tx_abandoned_old' => Http::response([
                'status' => 'success',
                'data' => [],
            ]),
        ]);
        config(['services.flutterwave.secret' => 'flw_test_secret']);
        $this->travelTo(now()->startOfMinute());

        $admin = User::factory()->create();
        $country = Country::where('code', 'GB')->firstOrFail();
        $price = $this->createPrice('starter', $country, '12345', 1900);
        $organization = $this->createOrganization($admin);
        $organization->update(['country_id' => $country->id]);
        $subscription = $this->createPendingFlutterwaveSubscription(
            $organization,
            $price,
            'tx_abandoned_old',
            ['checkout_expires_at' => now()->subMinutes(45)],
        );
        OrganizationSubscription::query()->whereKey($subscription->id)
            ->update(['updated_at' => now()->subMinutes(60)]);

        Artisan::call('app:verify-pending-subscriptions');

        $this->assertDatabaseHas('organization_subscriptions', [
            'id' => $subscription->id,
            'status' => 'cancelled',
        ]);
    }

    private function createOrganization(User $admin, int $memberLimit = 3): Organization
    {
        $country = Country::where('code', 'US')->with('billingCurrency')->firstOrFail();
        $freePrice = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', 'free'))
            ->where('currency_id', $country->billing_currency_id)
            ->firstOrFail();
        $organization = Organization::create([
            'name' => 'Subscription Test Organization',
            'created_by_id' => $admin->id,
            'country_id' => $country->id,
        ]);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $admin->id,
            'role' => 'ADMIN',
        ]);
        $plan = SubscriptionPlan::where('slug', 'free')->firstOrFail();
        $plan->update(['member_limit' => $memberLimit]);
        OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $plan->id,
            'subscription_plan_price_id' => $freePrice->id,
            'currency_code' => $country->billingCurrency->currency_code,
            'amount_minor' => $freePrice->amount_minor,
            'provider' => 'free',
            'status' => 'active',
        ]);

        return $organization;
    }

    private function priceFor(string $planSlug, string $currencyCode): SubscriptionPlanPrice
    {
        return SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('slug', $planSlug))
            ->whereHas('currency', fn ($query) => $query->where('currency_code', $currencyCode))
            ->firstOrFail();
    }

    private function createPaidSubscription(Organization $organization, array $attributes = []): OrganizationSubscription
    {
        $plan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        return OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $plan->id,
            'provider' => 'paystack',
            'status' => 'active',
            ...$attributes,
        ]);
    }

    private function createPendingPaystackSubscription(
        Organization $organization,
        string $reference,
        array $attributes = [],
    ): OrganizationSubscription {
        $price = $this->priceFor('starter', 'USD');

        return OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $price->subscription_plan_id,
            'subscription_plan_price_id' => $price->id,
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'provider' => 'paystack',
            'checkout_reference' => $reference,
            'status' => 'pending',
            ...$attributes,
        ]);
    }

    private function createPendingFlutterwaveSubscription(
        Organization $organization,
        SubscriptionPlanPrice $price,
        string $reference,
        array $attributes = [],
    ): OrganizationSubscription {
        return OrganizationSubscription::create([
            'organization_id' => $organization->id,
            'subscription_plan_id' => $price->subscription_plan_id,
            'subscription_plan_price_id' => $price->id,
            'currency_code' => $price->currency->currency_code,
            'amount_minor' => $price->amount_minor,
            'provider' => 'flutterwave',
            'checkout_reference' => $reference,
            'status' => 'pending',
            ...$attributes,
        ]);
    }

    public function test_country_without_direct_billing_currency_bills_in_usd_while_retaining_default_currency(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'ref_jp_usd_123',
                    'authorization_url' => 'https://checkout.paystack.test/jp-usd',
                ],
            ]),
        ]);
        config(['services.paystack.secret' => 'sk_test_123']);

        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $japan = Country::where('code', 'JP')->with(['defaultCurrency', 'billingCurrency'])->firstOrFail();
        $starterPlan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();

        $this->assertSame('JPY', $japan->currency);
        $this->assertSame('JPY', $japan->defaultCurrency->currency_code);
        $this->assertSame('USD', $japan->billingCurrency->currency_code);

        $this->actingAs($admin)
            ->post(route('organizations.store'), [
                'name' => 'Tokyo QA Team',
                'country_id' => $japan->id,
                'subscription_plan_id' => $starterPlan->id,
            ])
            ->assertRedirect('https://checkout.paystack.test/jp-usd');

        $organization = Organization::where('name', 'Tokyo QA Team')->firstOrFail();
        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'subscription_plan_id' => $starterPlan->id,
            'provider' => 'paystack',
            'currency_code' => 'USD',
            'amount_minor' => 499,
            'status' => 'pending',
        ]);
    }

    private function createPrice(
        string $planSlug,
        Country $country,
        ?string $providerPlanId,
        int $amountMinor,
    ): SubscriptionPlanPrice {
        return SubscriptionPlanPrice::create([
            'subscription_plan_id' => SubscriptionPlan::where('slug', $planSlug)->value('id'),
            'currency_id' => $country->billing_currency_id,
            'amount_minor' => $amountMinor,
            'provider_plan_id' => $providerPlanId,
            'is_active' => true,
        ]);
    }

    private function createProject(Organization $organization, User $creator, string $name): Project
    {
        return Project::create([
            'organization_id' => $organization->id,
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => $name,
            'created_by_id' => $creator->id,
        ]);
    }
}

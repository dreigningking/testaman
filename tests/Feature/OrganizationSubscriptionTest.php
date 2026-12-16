<?php

namespace Tests\Feature;

use App\Mail\OrganizationSubscriptionExpiring;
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
use Database\Seeders\GeographySeeder;
use Database\Seeders\SubscriptionPlanPriceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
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
            'https://api.paystack.co/plan' => Http::response([
                'status' => true,
                'data' => ['plan_code' => 'PLN_starter_usd'],
            ]),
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
            [],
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
        $this->assertNull($admin->fresh()->free_organization_claimed_at);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request['plan'] === 'PLN_starter_usd'
            && $request['amount'] === 499
            && $request['currency'] === 'USD');
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.paystack.co/plan'
            && $request['amount'] === 499
            && $request['currency'] === 'USD'
            && $request['interval'] === 'monthly');
        Http::assertSentCount(2);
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
            'https://api.paystack.co/plan' => Http::response([
                'status' => true,
                'data' => ['plan_code' => 'PLN_starter_usd'],
            ]),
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
            'https://api.paystack.co/plan' => Http::response([
                'status' => true,
                'data' => ['plan_code' => 'PLN_starter_usd'],
            ]),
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
        Http::assertSentCount(2);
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

    public function test_admin_cannot_change_an_active_paystack_plan_in_place(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        config(['services.paystack.secret' => 'sk_test_123']);
        $admin = User::factory()->create();
        $organization = $this->createOrganization($admin);
        $this->createPaidSubscription($organization, ['current_period_end' => now()->addMonth()]);
        $growthPlan = SubscriptionPlan::where('slug', 'growth')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('organizations.subscription.checkout', [$organization->id, $growthPlan->id]))
            ->assertRedirect()
            ->assertSessionHasErrors([
                'billing' => 'The plan could not be changed. Please try again or contact support.',
            ]);

        Http::assertNothingSent();
    }

    public function test_flutterwave_checkout_uses_country_currency_minor_units_and_recurring_plan(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.flutterwave.com/v3/payment-plans' => Http::response([
                'status' => 'success',
                'data' => ['id' => 12345],
            ]),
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
                [],
                [],
                [],
                ['HTTP_X_INERTIA' => 'true'],
            )
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://checkout.flutterwave.test/session');

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.flutterwave.com/v3/payment-plans'
            && $request['amount'] === '2500'
            && $request['currency'] === 'RWF'
            && $request['interval'] === 'monthly');
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.flutterwave.com/v3/payments'
            && $request['amount'] === '2500'
            && $request['currency'] === 'RWF'
            && $request['payment_plan'] === 12345);
        $this->assertDatabaseHas('organization_subscriptions', [
            'organization_id' => $organization->id,
            'subscription_plan_price_id' => $price->id,
            'provider' => 'flutterwave',
            'currency_code' => 'RWF',
            'amount_minor' => 2500,
            'status' => 'pending',
        ]);
        $this->assertSame('12345', $price->fresh()->provider_plan_id);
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

    public function test_expiry_command_notifies_billing_managers_once(): void
    {
        Mail::fake();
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
            'current_period_end' => now()->addDays(5),
            'auto_renew' => false,
        ]);

        Artisan::call('app:send-subscription-expiry-notices');
        Artisan::call('app:send-subscription-expiry-notices');

        Mail::assertSentCount(2);
        Mail::assertSent(OrganizationSubscriptionExpiring::class, fn (OrganizationSubscriptionExpiring $mail): bool => $mail->hasTo($admin->email)
            || $mail->hasTo($financeManager->email));
        $this->assertNotNull($subscription->fresh()->expiry_notice_sent_at);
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

    public function test_country_without_direct_billing_currency_bills_in_usd_while_retaining_default_currency(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.paystack.co/plan' => Http::response([
                'status' => true,
                'data' => ['plan_code' => 'PLN_starter_usd'],
            ]),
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
